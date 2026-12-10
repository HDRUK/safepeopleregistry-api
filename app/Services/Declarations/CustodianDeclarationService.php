<?php

namespace App\Services\Declarations;

use App\Enums\ValidationCheckAppliesTo;
use App\Exceptions\DeclarationException;
use App\Models\CustodianDeclaration;
use App\Models\CustodianDeclarationVersion;
use App\Models\CustodianHasFile;
use App\Models\File;
use App\Models\User;
use App\Models\ValidationCheck;
use App\Models\ValidationLog;
use App\Models\ProjectHasCustodian;
use App\Traits\ValidationManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Saves a Custodian's User declaration settings. A new immutable version is written only when
 * the content (type, text or PDF) changes; validity and the manual check are plain settings.
 */
class CustodianDeclarationService
{
    use ValidationManager;

    /**
     * @param array{type: string, body?: ?string, file_id?: ?int, validity_months?: ?int, requires_manual_check?: bool} $data
     */
    public function save(int $custodianId, array $data, ?User $by): CustodianDeclaration
    {
        return DB::transaction(function () use ($custodianId, $data, $by) {
            $declaration = CustodianDeclaration::lockForUpdate()->firstOrNew(['custodian_id' => $custodianId]);
            $declaration->fill([
                'validity_months' => $data['validity_months'] ?? null,
                'requires_manual_check' => (bool) ($data['requires_manual_check'] ?? false),
            ]);
            $declaration->save();

            $content = $this->content(
                $declaration,
                $data['type'],
                $data['body'] ?? null,
                isset($data['file_id']) ? (int) $data['file_id'] : null,
            );

            $current = $declaration->currentVersion;
            if (! $current || ! $current->hasSameContent($content)) {
                $version = CustodianDeclarationVersion::create([
                    'custodian_declaration_id' => $declaration->id,
                    'version' => ((int) $declaration->versions()->max('version')) + 1,
                    'created_by' => $by?->id,
                    ...$content,
                ]);
                $declaration->current_version_id = $version->id;
                $declaration->save();
            }

            $this->syncManualCheck($declaration);

            return $declaration->fresh(['currentVersion.file']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(CustodianDeclaration $declaration): array
    {
        return [
            'id' => $declaration->id,
            'custodian_id' => $declaration->custodian_id,
            'validity_months' => $declaration->validity_months,
            'requires_manual_check' => $declaration->requires_manual_check,
            'current_version' => $declaration->currentVersion?->toApiArray(),
            'updated_at' => $declaration->updated_at?->toJSON(),
        ];
    }

    /**
     * The content of the declaration being saved, in the shape of a version's content columns.
     *
     * @return array{type: string, body: ?string, file_id: ?int, content_hash: string}
     */
    private function content(CustodianDeclaration $declaration, string $type, ?string $body, ?int $fileId): array
    {
        if ($type === CustodianDeclaration::TYPE_EMBEDDED) {
            $body = str_replace("\r\n", "\n", trim((string) $body));

            return ['type' => $type, 'body' => $body, 'file_id' => null, 'content_hash' => hash('sha256', "embedded\n" . $body)];
        }

        $file = $fileId ? File::find($fileId) : null;

        // Ownership first, so the reply never reveals anything about another Custodian's file.
        // The file already published is allowed too, so declarations saved before uploads were
        // linked to their Custodian can still have their settings changed.
        $isOwn = $file && CustodianHasFile::where(['custodian_id' => $declaration->custodian_id, 'file_id' => $file->id])->exists();
        $isCurrent = $file && $declaration->currentVersion?->file_id === $file->id;
        if (! $file || ! $file->isType(File::FILE_TYPE_CUSTODIAN_DECLARATION) || (! $isOwn && ! $isCurrent)) {
            throw new DeclarationException('file_id', 'Choose a PDF declaration uploaded by this Custodian.');
        }

        if ($file->status !== File::FILE_STATUS_PROCESSED) {
            throw new DeclarationException('file_id', 'This PDF declaration has not passed its virus scan. Wait for the scan to finish, or upload it again.');
        }

        $disk = Storage::disk(config('speedi.system.scanning_filesystem_disk') . '_scanned');
        if (! $disk->exists($file->path)) {
            throw new DeclarationException('file_id', 'The uploaded declaration could not be found.');
        }

        return ['type' => $type, 'body' => null, 'file_id' => $file->id, 'content_hash' => hash('sha256', $disk->get($file->path))];
    }

    /**
     * Keeps the Custodian's "User declaration" manual check in line with the setting.
     * The check is disabled rather than deleted so its history survives; its validation logs follow.
     */
    private function syncManualCheck(CustodianDeclaration $declaration): void
    {
        $check = $declaration->validationCheck
            ?? ValidationCheck::where([
                'custodian_id' => $declaration->custodian_id,
                'name' => CustodianDeclaration::VALIDATION_CHECK_NAME,
            ])->first();

        if (! $declaration->requires_manual_check) {
            if ($check && $check->enabled) {
                $check->update(['enabled' => false]);
                ValidationLog::withDisabled()->where('validation_check_id', $check->id)->update(['enabled' => 0]);
            }

            return;
        }

        if (! $check) {
            // The ValidationCheckObserver creates the per-project validation logs.
            $check = ValidationCheck::create([
                'custodian_id' => $declaration->custodian_id,
                'name' => CustodianDeclaration::VALIDATION_CHECK_NAME,
                'description' => CustodianDeclaration::VALIDATION_CHECK_DESCRIPTION,
                'applies_to' => ValidationCheckAppliesTo::ProjectUser,
                'enabled' => true,
            ]);
        } elseif (! $check->enabled) {
            $check->update(['enabled' => true]);
            ValidationLog::withDisabled()->where('validation_check_id', $check->id)->update(['enabled' => 1]);
            // Back-fill logs for project Users added while the check was off (idempotent).
            $this->updateCustodianProjectUserSingleValidationCheck(
                ProjectHasCustodian::where('custodian_id', $declaration->custodian_id)->pluck('project_id')->all(),
                $check->id,
                null,
                $declaration->custodian_id,
            );
        }

        if ($declaration->validation_check_id !== $check->id) {
            $declaration->validation_check_id = $check->id;
            $declaration->save();
        }
    }
}
