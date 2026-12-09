<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * An immutable version of a Custodian's User declaration.
 *
 * @OA\Schema(
 *     schema="CustodianDeclarationVersion",
 *     type="object",
 *     title="CustodianDeclarationVersion",
 *     @OA\Property(property="id", type="integer", example=3),
 *     @OA\Property(property="version", type="integer", example=3),
 *     @OA\Property(property="type", type="string", enum={"embedded", "pdf"}),
 *     @OA\Property(property="body", type="string", nullable=true),
 *     @OA\Property(property="file", type="object", nullable=true,
 *         @OA\Property(property="id", type="integer"),
 *         @OA\Property(property="name", type="string")
 *     ),
 *     @OA\Property(property="created_at", type="string", format="date-time")
 * )
 *
 * @property int $id
 * @property int $custodian_declaration_id
 * @property int $version
 * @property string $type
 * @property string|null $body
 * @property int|null $file_id
 * @property string $content_hash
 * @property int|null $created_by
 * @property-read CustodianDeclaration $declaration
 * @property-read File|null $file
 */
class CustodianDeclarationVersion extends Model
{
    protected $fillable = [
        'custodian_declaration_id',
        'version',
        'type',
        'body',
        'file_id',
        'content_hash',
        'created_by',
    ];

    protected $casts = [
        'version' => 'integer',
        'file_id' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Declaration versions are immutable; save a new version instead.');
        });
    }

    public function declaration(): BelongsTo
    {
        return $this->belongsTo(CustodianDeclaration::class, 'custodian_declaration_id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    /**
     * Whether saving this content would leave the declaration unchanged.
     *
     * @param array{type: string, body: ?string, file_id: ?int, content_hash: string} $content
     */
    public function hasSameContent(array $content): bool
    {
        return $this->type === $content['type']
            && $this->file_id === $content['file_id']
            && $this->content_hash === $content['content_hash'];
    }

    /**
     * API shape. The body is optional so lists stay light.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(bool $withBody = true): array
    {
        $data = [
            'id' => $this->id,
            'version' => $this->version,
            'type' => $this->type,
            'file' => $this->file ? ['id' => $this->file->id, 'name' => $this->file->name] : null,
            'created_at' => $this->created_at?->toJSON(),
        ];

        if ($withBody) {
            $data['body'] = $this->body;
        }

        return $data;
    }
}
