<?php

namespace App\Models;

use DB;
use App\Enums\OrganisationRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use App\Traits\SearchManager;
use App\Traits\ActionManager;
use App\Traits\StateWorkflow;
use App\Traits\FilterManager;
use App\Traits\TeamInviteStatus;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;
use Laravel\Pennant\Feature;
use Hdruk\LaravelHubspotManager\Traits\HasHubspotContact;
use Hdruk\LaravelHubspotManager\Support\HubspotOwnership;
use LogicException;

/**
 * @OA\Schema (
 *      schema="User",
 *      title="User",
 *      description="User model",
 *      @OA\Property(
 *          property="id",
 *          type="integer",
 *          example="123"
 *      ),
 *      @OA\Property(
 *          property="created_at",
 *          type="string",
 *          example="2024-02-04 12:00:00"
 *      ),
 *      @OA\Property(
 *          property="updated_at",
 *          type="string",
 *          example="2024-02-04 12:01:00"
 *      ),
 *      @OA\Property(
 *          property="first_name",
 *          type="string",
 *          example="A"
 *      ),
 *      @OA\Property(
 *          property="last_name",
 *          type="string",
 *          example="Researcher"
 *      ),
 *      @OA\Property(
 *          property="email",
 *          type="string",
 *          example="person@somewhere.com"
 *      ),
 *      @OA\Property(
 *          property="email_verified_at",
 *          type="string",
 *          example="2024-02-04 12:00:00"
 *      ),
 *      @OA\Property(
 *          property="consent_scrape",
 *          type="boolean",
 *          example="true"
 *      ),
 *      @OA\Property(
 *          property="public_opt_in",
 *          type="boolean",
 *          example="true"
 *      ),
 *      @OA\Property(
 *          property="organisation_id",
 *          type="integer",
 *          example="123"
 *      ),
 *      @OA\Property(
 *          property="orcid_scanning",
 *          type="integer",
 *          example="1"
 *      ),
 *      @OA\Property(
 *          property="orcid_scanning_completed_at",
 *          type="string",
 *          example="2024-02-04 12:01:00"
 *      ),
 *      @OA\Property(
 *          property="location",
 *          type="string",
 *          example="United Kingdom"
 *      ),
 *      @OA\Property(
 *          property="t_and_c_agreed",
 *          type="boolean",
 *          example="true"
 *      ),
 *      @OA\Property(
 *          property="t_and_c_agreement_date",
 *          type="string",
 *          example="2024-02-04 12:00:00"
 *      )
 * )
 *
 * @property \Illuminate\Notifications\DatabaseNotificationCollection<int, \Illuminate\Notifications\DatabaseNotification> $unreadNotifications
 * @property-read \App\Models\ModelState|null $modelState
 * @method \Illuminate\Database\Eloquent\Relations\MorphMany<\Illuminate\Notifications\DatabaseNotification, $this> unreadNotifications()
 * @property-read string $status
 * @property-read mixed $evaluation
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\User searchViaRequest(array|null $input = null)
 *
 * @mixin \Eloquent
 */
class User extends Authenticatable
{
    use HasFactory;
    use Notifiable;
    use SearchManager;
    use ActionManager;
    use StateWorkflow;
    use FilterManager;
    use TeamInviteStatus;
    use LogsActivity;
    use HasHubspotContact;

    public const GROUP_USERS = 'USERS';
    public const GROUP_ORGANISATIONS = 'ORGANISATIONS';
    public const GROUP_ADMINS = 'ADMINS';
    public const GROUP_CUSTODIANS = 'CUSTODIANS';

    public const GROUP_KC_USERS = '\Researchers';
    public const GROUP_KC_ORGANISATIONS = '\Organisations';
    public const GROUP_KC_CUSTODIANS = '\Custodians';
    public const GROUP_KC_ADMINS = '\Admins';

    private const HUBSPOT_PREFIX = 'safe_people_registry';

    protected static array $transitions = [
        State::STATE_REGISTERED => [
            State::STATE_PENDING,
            State::STATE_FORM_RECEIVED,
        ],
        State::STATE_PENDING => [
            State::STATE_FORM_RECEIVED,
            State::STATE_VALIDATION_IN_PROGRESS,
        ],
        State::STATE_FORM_RECEIVED => [
            State::STATE_VALIDATION_IN_PROGRESS,
            State::STATE_MORE_USER_INFO_REQ,
        ],
        State::STATE_VALIDATION_IN_PROGRESS => [
            State::STATE_VALIDATION_COMPLETE,
            State::STATE_MORE_USER_INFO_REQ,
            State::STATE_ESCALATE_VALIDATION,
            State::STATE_VALIDATED,
        ],
        State::STATE_VALIDATION_COMPLETE => [
            State::STATE_ESCALATE_VALIDATION,
            State::STATE_VALIDATED,
        ],
        State::STATE_MORE_USER_INFO_REQ => [
            State::STATE_ESCALATE_VALIDATION,
            State::STATE_VALIDATED,
        ],
        State::STATE_ESCALATE_VALIDATION => [
            State::STATE_VALIDATED,
        ],
        State::STATE_VALIDATED => [],
    ];

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'registry_id',
        'provider',
        'keycloak_id',
        'user_group',
        'consent_scrape',
        'unclaimed',
        'feed_source',
        'public_opt_in',
        'organisation_id',
        'custodian_id',
        'custodian_user_id',
        'orc_id',
        'orcid_scanning',
        'orcid_scanning_completed_at',
        'is_delegate',
        'is_org_admin',
        'role',
        'location',
        't_and_c_agreed',
        't_and_c_agreement_date',
        'invited_by',
    ];

    // Set explicitly where an SRO is appointed, never from request input.
    protected $guarded = [
        'is_sro',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            // is_sro is guarded rather than fillable, but SRO changes must still be audited.
            ->logOnly([...$this->fillable, 'is_sro'])
            ->logOnlyDirty()
            ->useLogName('user')
            ->dontSubmitEmptyLogs();
    }

    protected static array $searchableColumns = [
        'name',
        'first_name',
        'last_name',
        'email',
        'user_group',
        'registry_id'
    ];

    protected static array $sortableColumns = [
        'first_name',
        'last_name',
        'email',
    ];

    public const ACTION_PROFILE_COMPLETED = 'profile_completed';
    public const ACTION_AFFILIATIONS_COMPLETE = 'affiliations_complete';
    public const ACTION_TRAINING_COMPLETE = 'training_complete';
    public const ACTION_PROJECTS_REVIEW = 'projects_review';

    protected static array $defaultActions = [
        self::ACTION_PROFILE_COMPLETED,
        self::ACTION_AFFILIATIONS_COMPLETE,
        self::ACTION_TRAINING_COMPLETE,
        self::ACTION_PROJECTS_REVIEW
    ];

    /**
     * The attributes that should be hidden for serialization.
     */
    protected $hidden = [
        'provider',
        'password',
        'keycloak_id',
        'otp',
    ];

    /**
     * The attributes that should be cast.
     */
    protected $casts = [
        'consent_scrape' => 'boolean',
        'orcid_scanning' => 'boolean',
        'is_sro' => 'boolean',
        'unclaimed' => 'boolean',
    ];

    protected $appends = ['status', 'evaluation'];

    protected static function boot()
    {
        parent::boot();

        static::created(function ($model) {
            if ($model->user_group === self::GROUP_USERS && $model->unclaimed === false) {
                $model->setState(State::STATE_INVITED);
                $model->save();
            }
        });
    }

    public function getStatusAttribute(): string
    {
        return $this->unclaimed === true ? State::STATE_INVITED : State::STATE_REGISTERED;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<\App\Models\Permission, \App\Models\User>
     */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(
            Permission::class,
            'user_has_custodian_permissions',
        );
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\Registry, \App\Models\User>
     */
    public function registry(): BelongsTo
    {
        return $this->belongsTo(
            Registry::class
        );
    }

    public function hasCurrentAffiliation(): bool
    {
        if ($this->registry_id === null) {
            return false;
        }

        return Affiliation::where('registry_id', $this->registry_id)
            ->current()
            ->whereHas('modelState.state', function (Builder $query) {
                $query->whereIn('slug', Affiliation::RESEARCHER_DONE_STATES);
            })
            ->exists();
    }

    public function registrationAffiliation(): ?Affiliation
    {
        if ($this->registry_id === null) {
            return null;
        }

        $inState = fn (string $state) => Affiliation::with('organisation')
            ->where('registry_id', $this->registry_id)
            ->current()
            ->whereHas('modelState.state', function (Builder $query) use ($state) {
                $query->where('slug', $state);
            });

        return $inState(State::STATE_AFFILIATION_EMAIL_VERIFY)->orderByDesc('id')->first()
            ?? $inState(State::STATE_AFFILIATION_INFO_REQUIRED)->orderBy('id')->first();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<\App\Models\PendingInvite, \App\Models\User>
     */
    public function pendingInvites(): HasMany
    {
        return $this->hasMany(PendingInvite::class);
    }

    /**
     * Get the organisation related to the user.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\Organisation, \App\Models\User>
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(
            Organisation::class
        );
    }

    /**
     * Get the custodian related to the user.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\Custodian, \App\Models\User>
     */
    public function custodian(): BelongsTo
    {
        return $this->belongsTo(
            Custodian::class
        );
    }

    /**
     * Get the custodian user related to the user.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\CustodianUser, \App\Models\User>
     */
    public function custodian_user(): BelongsTo
    {
        return $this->belongsTo(
            CustodianUser::class
        );
    }

    /**
     * Get the organisation related to the affiliation.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<\App\Models\Department, \App\Models\User>
     */
    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(
            Department::class,
            'user_has_departments'
        );
    }

    public function modelState(): MorphOne
    {
        return $this->morphOne(ModelState::class, 'stateable');
    }

    public static function searchByEmail(string $email): \stdClass|null
    {
        $results = DB::select(
            '
            SELECT \'users\' as source, registry_id
            FROM users
            where email = ?

            UNION ALL
            
            SELECT \'affiliations\' as source, registry_id
            FROM affiliations
            WHERE email = ?
            ',
            [$email, $email]
        );

        $records = collect($results)->toArray();
        if (count($records)) {
            unset($results);
            return $records[0];
        }

        unset($results);
        return null;
    }

    public function getEvaluationAttribute()
    {
        return $this->attributes['evaluation'] ?? null;
    }

    public function scopeFromProject($query, $projectId)
    {
        return $query->whereHas('registry.projectUsers', function ($q) use ($projectId) {
            $q->where('project_id', $projectId);
        });
    }

    public function projectUsers()
    {
        return $this->hasManyThrough(
            ProjectHasUser::class,
            Registry::class,
            'id',                    // Registry.id (primary key)
            'user_digital_ident',    // ProjectHasRegistry.user_digital_ident
            'registry_id',           // User.registry_id (foreign key)
            'digi_ident'             // Registry.digi_ident
        );
    }

    public function invitedBy()
    {
        return $this->belongsTo(
            User::class,
            'invited_by'
        );
    }

    public function scopeWithProjectMembership($query, $projectId)
    {
        return $query->withExists([
            'projectUsers as is_project_member' => function ($q) use ($projectId) {
                $q->where('project_id', $projectId);
            }
        ]);
    }

    public function actionLogs(): MorphMany
    {
        return $this->morphMany(ActionLog::class, 'entity');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<\App\Models\UserIdentity, \App\Models\User>
     */
    public function identities(): HasMany
    {
        return $this->hasMany(UserIdentity::class);
    }

    public function isAdmin(): bool
    {
        return $this->user_group === self::GROUP_ADMINS;
    }

    public function isOrganisation(): bool
    {
        return $this->user_group === self::GROUP_ORGANISATIONS;
    }

    public function inGroup(array $groups): bool
    {
        return in_array($this->user_group, $groups);
    }

    /**
     * is_sro takes precedence over is_delegate; any other organisation user is a delegate.
     * Organisation users detached from their organisation have no role.
     */
    public function organisationRole(): ?OrganisationRole
    {
        if (!$this->isOrganisation() || $this->organisation_id === null) {
            return null;
        }

        return $this->is_sro ? OrganisationRole::Sro : OrganisationRole::Delegate;
    }

    /**
     * Query equivalent of organisationRole() === OrganisationRole::Sro.
     */
    public function scopeSros(Builder $query): Builder
    {
        return $query->where('user_group', self::GROUP_ORGANISATIONS)
            ->whereNotNull('organisation_id')
            ->where('is_sro', 1);
    }

    /**
     * Query equivalent of organisationRole() === OrganisationRole::Delegate.
     */
    public function scopeDelegates(Builder $query): Builder
    {
        return $query->where('user_group', self::GROUP_ORGANISATIONS)
            ->whereNotNull('organisation_id')
            ->where('is_sro', 0);
    }

    public static function getTransitions(): array
    {
        return static::$transitions;
    }

    public function toHubspotProperties(): array
    {
        $env_property = $this->hubspotEnvironmentProperty();
        $persona_property = $this->hubspotPersonaProperty();

        $group_map = [
            self::GROUP_USERS => 'Researcher/Innovator (User)',
            self::GROUP_ORGANISATIONS => 'Organisation - employing or educating the researcher/innovator',
            self::GROUP_CUSTODIANS => 'Data Custodian',
        ];

        return [
            'email'     => $this->email,
            'firstname' => $this->first_name,
            'lastname' => $this->last_name,
            ...($env_property !== null ? [$env_property => true] : []),
            ...($persona_property !== null ? [$persona_property => $group_map[$this->user_group] ?? null] : []),
        ];
    }

    public function hubspotOwnership(): HubspotOwnership
    {
        $env_property = $this->hubspotEnvironmentProperty()
            ?? throw new LogicException(
                "No HubSpot environment property for '" . app()->environment() . "'. "
                . 'Add it to the environment map, or set HUBSPOT_INTEGRATION_ENABLED=false.'
            );
        $persona_property = $this->hubspotPersonaProperty();

        return HubspotOwnership::owns(
            $env_property,
            ...($persona_property !== null ? [$persona_property] : []),
        );
    }

    /**
     * The HubSpot property flagging which environment this contact belongs to,
     * or null for environments not in the map (e.g. testing, local).
     */
    private function hubspotEnvironmentProperty(): ?string
    {
        // We are defensive here, handling multiple possible environment names,
        // so as not to be tripped over by some unexpected environment name in a future deployment.
        $env_map = [
            'development' => self::HUBSPOT_PREFIX . '_development',
            'dev' => self::HUBSPOT_PREFIX . '_development',
            'preprod' => self::HUBSPOT_PREFIX . '_preproduction',
            'preproduction' => self::HUBSPOT_PREFIX . '_preproduction',
            'prod' => self::HUBSPOT_PREFIX . '_production',
            'production' => self::HUBSPOT_PREFIX . '_production',
        ];

        return $env_map[app()->environment()] ?? null;
    }

    /**
     * The HubSpot persona property, which only exists in production.
     */
    private function hubspotPersonaProperty(): ?string
    {
        return $this->hubspotEnvironmentProperty() === self::HUBSPOT_PREFIX . '_production'
            ? self::HUBSPOT_PREFIX . '__prod_persona'
            : null;
    }

    public static function hubspotSyncEnabled(): bool
    {
        // An explicit 'for' scope: this function is also called
        // in queue workers and console commands, where no user is
        // logged in, so the scope must be global.
        return Feature::for(null)->active('HubspotEnabled');
    }
}
