<?php

namespace App\Models;

use App\Services\Declarations\DeclarationSeal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A User's signature of one version of a Custodian's declaration.
 *
 * Everything except the reminder timestamps is covered by the seal, and the model refuses
 * to change sealed fields once written.
 *
 * @OA\Schema(
 *     schema="UserDeclarationSignature",
 *     type="object",
 *     title="UserDeclarationSignature",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="custodian_id", type="integer"),
 *     @OA\Property(property="registry_id", type="integer"),
 *     @OA\Property(property="method", type="string", enum={"typed", "upload"}),
 *     @OA\Property(property="signed_name", type="string", nullable=true),
 *     @OA\Property(property="signed_at", type="string", format="date-time"),
 *     @OA\Property(property="expires_at", type="string", format="date-time", nullable=true),
 *     @OA\Property(property="status", type="string", enum={"signed", "expired"}),
 *     @OA\Property(property="version", ref="#/components/schemas/CustodianDeclarationVersion"),
 *     @OA\Property(property="file", type="object", nullable=true,
 *         @OA\Property(property="id", type="integer"),
 *         @OA\Property(property="name", type="string")
 *     )
 * )
 *
 * @property int $id
 * @property int $custodian_declaration_version_id
 * @property int $custodian_id
 * @property int $registry_id
 * @property int $user_id
 * @property string $method
 * @property string|null $signed_name
 * @property int|null $file_id
 * @property int|null $certificate_file_id
 * @property Carbon $signed_at
 * @property Carbon|null $expires_at
 * @property string $content_hash
 * @property string $seal
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon|null $expiry_warning_sent_at
 * @property Carbon|null $expired_notified_at
 * @property-read CustodianDeclarationVersion $version
 * @property-read Custodian $custodian
 * @property-read User $user
 * @property-read File|null $file
 * @property-read File|null $certificateFile
 */
class UserDeclarationSignature extends Model
{
    public const METHOD_TYPED = 'typed';
    public const METHOD_UPLOAD = 'upload';

    public const STATUS_SIGNED = 'signed';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_NOT_SIGNED = 'not_signed';

    /** Fields that may change after signing. They are not part of the seal. */
    private const MUTABLE = ['expiry_warning_sent_at', 'expired_notified_at', 'certificate_file_id', 'updated_at'];

    protected $fillable = [
        'custodian_declaration_version_id',
        'custodian_id',
        'registry_id',
        'user_id',
        'method',
        'signed_name',
        'file_id',
        'certificate_file_id',
        'signed_at',
        'expires_at',
        'content_hash',
        'seal',
        'ip_address',
        'user_agent',
        'expiry_warning_sent_at',
        'expired_notified_at',
    ];

    protected $casts = [
        'signed_at' => 'datetime',
        'expires_at' => 'datetime',
        'expiry_warning_sent_at' => 'datetime',
        'expired_notified_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $signature) {
            $changed = array_diff(array_keys($signature->getDirty()), self::MUTABLE);
            if ($changed !== []) {
                throw new LogicException('Signed declarations cannot be changed: ' . implode(', ', $changed));
            }
        });
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(CustodianDeclarationVersion::class, 'custodian_declaration_version_id');
    }

    public function custodian(): BelongsTo
    {
        return $this->belongsTo(Custodian::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    public function certificateFile(): BelongsTo
    {
        return $this->belongsTo(File::class, 'certificate_file_id');
    }

    /**
     * The newest signature per (registry, custodian): the one that decides the User's status.
     */
    public function scopeLatestPerCustodian(Builder $query): Builder
    {
        return $query->whereNotExists(function ($sub) {
            $sub->selectRaw('1')
                ->from('user_declaration_signatures as newer')
                ->whereColumn('newer.registry_id', 'user_declaration_signatures.registry_id')
                ->whereColumn('newer.custodian_id', 'user_declaration_signatures.custodian_id')
                ->where(function ($q) {
                    $q->whereColumn('newer.signed_at', '>', 'user_declaration_signatures.signed_at')
                        ->orWhere(function ($q) {
                            $q->whereColumn('newer.signed_at', 'user_declaration_signatures.signed_at')
                                ->whereColumn('newer.id', '>', 'user_declaration_signatures.id');
                        });
                });
        });
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lte(Carbon::now());
    }

    public function status(): string
    {
        return $this->isExpired() ? self::STATUS_EXPIRED : self::STATUS_SIGNED;
    }

    /**
     * The evidence covered by the seal. Timestamps are normalised to UTC ISO-8601 so the
     * payload is identical whether built before saving or after reading back.
     *
     * @return array<string, mixed>
     */
    public function sealPayload(): array
    {
        $iso = fn ($date) => $date ? Carbon::parse($date)->utc()->format('Y-m-d\TH:i:s\Z') : null;

        return [
            'version_id' => (int) $this->custodian_declaration_version_id,
            'custodian_id' => (int) $this->custodian_id,
            'registry_id' => (int) $this->registry_id,
            'user_id' => (int) $this->user_id,
            'method' => $this->method,
            'signed_name' => $this->signed_name,
            'file_id' => $this->file_id === null ? null : (int) $this->file_id,
            'signed_at' => $iso($this->signed_at),
            'expires_at' => $iso($this->expires_at),
            'content_hash' => $this->content_hash,
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
        ];
    }

    public function hasValidSeal(): bool
    {
        return app(DeclarationSeal::class)->verify($this->sealPayload(), (string) $this->seal);
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'custodian_id' => $this->custodian_id,
            'registry_id' => $this->registry_id,
            'method' => $this->method,
            'signed_name' => $this->signed_name,
            'signed_at' => $this->signed_at->toJSON(),
            'expires_at' => $this->expires_at?->toJSON(),
            'status' => $this->status(),
            'version' => $this->version->toApiArray(),
            'file' => $this->file ? ['id' => $this->file->id, 'name' => $this->file->name] : null,
        ];
    }
}
