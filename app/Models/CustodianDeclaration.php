<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @OA\Schema(
 *     schema="CustodianDeclaration",
 *     type="object",
 *     title="CustodianDeclaration",
 *     description="A Custodian's User declaration settings and its current version",
 *     @OA\Property(property="id", type="integer", example=1),
 *     @OA\Property(property="custodian_id", type="integer", example=1),
 *     @OA\Property(property="validity_months", type="integer", nullable=true, example=12, description="null = indefinite"),
 *     @OA\Property(property="requires_manual_check", type="boolean", example=true),
 *     @OA\Property(property="current_version", ref="#/components/schemas/CustodianDeclarationVersion"),
 *     @OA\Property(property="updated_at", type="string", format="date-time")
 * )
 *
 * @property int $id
 * @property int $custodian_id
 * @property int|null $validity_months
 * @property bool $requires_manual_check
 * @property int|null $validation_check_id
 * @property int|null $current_version_id
 * @property-read Custodian $custodian
 * @property-read CustodianDeclarationVersion|null $currentVersion
 * @property-read ValidationCheck|null $validationCheck
 */
class CustodianDeclaration extends Model
{
    public const TYPE_EMBEDDED = 'embedded';
    public const TYPE_PDF = 'pdf';
    public const TYPES = [self::TYPE_EMBEDDED, self::TYPE_PDF];

    /** Validity periods offered to Custodians, in months. null = indefinite. */
    public const VALIDITY_OPTIONS = [6, 12, 24, 36];

    public const VALIDATION_CHECK_NAME = 'user_declaration_signed';
    public const VALIDATION_CHECK_DESCRIPTION = 'Has the User signed your User declaration and is it still in date?';

    protected $fillable = [
        'custodian_id',
        'validity_months',
        'requires_manual_check',
        'validation_check_id',
        'current_version_id',
    ];

    protected $casts = [
        'validity_months' => 'integer',
        'requires_manual_check' => 'boolean',
    ];

    protected $hidden = ['validation_check_id', 'current_version_id'];

    public function custodian(): BelongsTo
    {
        return $this->belongsTo(Custodian::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(CustodianDeclarationVersion::class);
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(CustodianDeclarationVersion::class, 'current_version_id');
    }

    public function validationCheck(): BelongsTo
    {
        return $this->belongsTo(ValidationCheck::class);
    }
}
