<?php

namespace Tests\Traits;

use App\Models\Custodian;
use App\Models\CustodianDeclaration;
use App\Models\CustodianHasFile;
use App\Models\CustodianHasProjectUser;
use App\Models\File;
use App\Models\Project;
use App\Models\ProjectHasCustodian;
use App\Models\ProjectHasUser;
use App\Models\RegistryHasFile;
use App\Models\User;
use App\Services\Declarations\CustodianDeclarationService;
use Illuminate\Support\Facades\Storage;

/**
 * Shared set-up for the User declaration tests.
 */
trait DeclarationFixtures
{
    protected function scannedDisk(): string
    {
        return config('speedi.system.scanning_filesystem_disk') . '_scanned';
    }

    /**
     * Configure (or reconfigure) a Custodian's declaration through the service, as the API does.
     *
     * @param array<string, mixed> $attributes
     */
    protected function configureDeclaration(int $custodianId, array $attributes = [], ?User $by = null): CustodianDeclaration
    {
        return app(CustodianDeclarationService::class)->save($custodianId, array_merge([
            'type' => 'embedded',
            'body' => "I will keep the data safe.\nI will not re-identify individuals.",
            'validity_months' => 12,
            'requires_manual_check' => false,
        ], $attributes), $by ?? $this->custodian_admin);
    }

    /**
     * Put the User on a new project that the Custodian is attached to.
     */
    protected function linkUserToCustodian(User $user, int $custodianId, string $title = 'Example Project'): Project
    {
        $project = Project::factory()->create(['title' => $title]);

        ProjectHasCustodian::create([
            'project_id' => $project->id,
            'custodian_id' => $custodianId,
        ]);

        $projectUser = ProjectHasUser::create([
            'project_id' => $project->id,
            'user_digital_ident' => $user->registry->digi_ident,
            'project_role_id' => 1,
        ]);

        CustodianHasProjectUser::create([
            'custodian_id' => $custodianId,
            'project_has_user_id' => $projectUser->id,
        ]);

        return $project;
    }

    /**
     * A file that has already passed the virus scan and sits on the scanned disk.
     */
    protected function makeProcessedFile(string $type, ?int $registryId = null, string $status = File::FILE_STATUS_PROCESSED): File
    {
        $path = uniqid('declaration_', true) . '.pdf';
        Storage::disk($this->scannedDisk())->put($path, "%PDF-1.4\n% test file\n");

        $file = File::create([
            'name' => 'declaration.pdf',
            'type' => $type,
            'path' => $path,
            'status' => $status,
        ]);

        if ($registryId) {
            RegistryHasFile::create(['registry_id' => $registryId, 'file_id' => $file->id]);
        }

        return $file;
    }

    /**
     * A Custodian's own scanned declaration PDF, linked to the Custodian as an upload would be.
     */
    protected function makeCustodianDeclarationFile(int $custodianId, string $status = File::FILE_STATUS_PROCESSED): File
    {
        $file = $this->makeProcessedFile(File::FILE_TYPE_CUSTODIAN_DECLARATION, null, $status);
        CustodianHasFile::create(['custodian_id' => $custodianId, 'file_id' => $file->id]);

        return $file;
    }

    protected function fullName(User $user): string
    {
        return trim($user->first_name . ' ' . $user->last_name);
    }

    protected function otherCustodian(): Custodian
    {
        return Custodian::factory()->create(['enabled' => 1]);
    }
}
