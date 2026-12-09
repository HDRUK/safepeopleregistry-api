<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 *  @OA\Schema(
 *     schema="File",
 *     type="object",
 *     title="File",
 *     description="Model representing files",
 *     @OA\Property(
 *         property="id",
 *         type="integer",
 *         example=1,
 *         description="Unique identifier for the file"
 *     ),
 *     @OA\Property(
 *         property="name",
 *         type="string",
 *         example="Researcher List",
 *         description="Name of the file"
 *     ),
 *     @OA\Property(
 *         property="type",
 *         type="string",
 *         example="researcher_list",
 *         description="Type of the file"
 *     ),
 *     @OA\Property(
 *         property="path",
 *         type="string",
 *         example="/uploads/researcher_list.csv",
 *         description="Path to the file"
 *     ),
 *     @OA\Property(
 *         property="status",
 *         type="string",
 *         example="processed",
 *         description="Status of the file"
 *     ),
 *     @OA\Property(
 *         property="created_at",
 *         type="string",
 *         format="date-time",
 *         example="2025-06-25T12:00:00Z",
 *         description="Timestamp when the file was created"
 *     ),
 *     @OA\Property(
 *         property="updated_at",
 *         type="string",
 *         format="date-time",
 *         example="2025-06-25T12:00:00Z",
 *         description="Timestamp when the file was last updated"
 *     )
 * )
 *
 * @property int $id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property string $name
 * @property string $type
 * @property string $path
 * @property string $status
 * @method static \Illuminate\Database\Eloquent\Builder<static>|File newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|File newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|File query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|File whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|File whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|File whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|File wherePath($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|File whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|File whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|File whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class File extends Model
{
    use HasFactory;

    protected $table = 'files';

    public $timestamps = true;

    public const FILE_STATUS_PENDING = 'pending';
    public const FILE_STATUS_PROCESSED = 'processed';
    public const FILE_STATUS_FAILED = 'failed';

    public const FILE_TYPE_RESEARCHER_LIST = 'researcher_list';
    public const FILE_TYPE_CV = 'cv';
    public const FILE_TYPE_TRAINING_EVIDENCE = 'training_evidence';
    public const FILE_TYPE_DECLARATION_SRO = 'declaration_sro';
    // User declarations: the Custodian's PDF, a User's signed scan, and the generated certificate of signing.
    public const FILE_TYPE_CUSTODIAN_DECLARATION = 'custodian_declaration';
    public const FILE_TYPE_USER_DECLARATION = 'user_declaration';
    public const FILE_TYPE_USER_DECLARATION_CERTIFICATE = 'user_declaration_certificate';

    public const FILE_TYPE_CERTIFICATION_CECERTIFIED = 'certification_cecertified';
    public const FILE_TYPE_CERTIFICATION_CEPLUSCERTIFIED = 'certification_cepluscertified';
    public const FILE_TYPE_CERTIFICATION_ISO27001CERTIFIED = 'certification_iso27001certified';
    public const FILE_TYPE_CERTIFICATION_DSPTKCERTIFIED = 'certification_dsptkcertified';

    protected $fillable = [
        'name',
        'type',
        'path',
        'status',
    ];

    /**
     * Files of the given type. Types are stored as the client sends them
     * (the web app sends upper case), so compare without case.
     */
    public function scopeOfType(Builder $query, string $type): Builder
    {
        // Qualified, as relations such as Organisation::files() join a pivot.
        return $query->whereRaw(
            'LOWER(' . $query->qualifyColumn('type') . ') = ?',
            [strtolower($type)]
        );
    }

    /**
     * Most recently uploaded first. Timestamps are only accurate to the
     * second, so ids break ties between files uploaded together.
     */
    public function scopeLatestUploaded(Builder $query): Builder
    {
        return $query
            ->orderByDesc($query->qualifyColumn('created_at'))
            ->orderByDesc($query->qualifyColumn('id'));
    }

    public function isType(string $type): bool
    {
        return strtolower($this->type) === strtolower($type);
    }
}
