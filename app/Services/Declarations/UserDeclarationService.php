<?php

namespace App\Services\Declarations;

use App\Exceptions\DeclarationException;
use App\Models\CustodianDeclaration;
use App\Models\CustodianHasProjectUser;
use App\Models\File;
use App\Models\Registry;
use App\Models\RegistryHasFile;
use App\Models\User;
use App\Models\UserDeclarationSignature;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Signing User declarations, and working out a User's status for each Custodian.
 */
class UserDeclarationService
{
    public function __construct(
        private readonly DeclarationSeal $seal,
        private readonly DeclarationPdfRenderer $renderer,
    ) {
    }

    // ------------------------------------------------------------------ signing

    public function signTyped(User $user, CustodianDeclaration $declaration, string $typedName, ?string $ip, ?string $userAgent): UserDeclarationSignature
    {
        $version = $this->currentVersionOrFail($declaration);
        if ($version->type !== CustodianDeclaration::TYPE_EMBEDDED) {
            throw new DeclarationException('file_id', 'This declaration must be signed by uploading a signed copy.');
        }

        $typedName = $this->collapse($typedName);
        if ($typedName === '') {
            throw new DeclarationException('signed_name', 'Type your full name to sign this declaration.', 'REQUIRED');
        }
        if ($this->normalise($typedName) !== $this->normalise($user->first_name . ' ' . $user->last_name)) {
            throw new DeclarationException('signed_name', 'The name you typed does not match the name on your profile.');
        }

        return DB::transaction(function () use ($user, $declaration, $version, $typedName, $ip, $userAgent) {
            $signature = $this->createSealed($user, $declaration, $version, [
                'method' => UserDeclarationSignature::METHOD_TYPED,
                'signed_name' => $typedName,
            ], $ip, $userAgent);

            $signature->certificate_file_id = $this->storeCertificate($signature)->id;
            $signature->save();

            return $signature;
        });
    }

    public function signUpload(User $user, CustodianDeclaration $declaration, int $fileId, ?string $ip, ?string $userAgent): UserDeclarationSignature
    {
        $version = $this->currentVersionOrFail($declaration);
        if ($version->type !== CustodianDeclaration::TYPE_PDF) {
            throw new DeclarationException('signed_name', 'This declaration must be signed by typing your name.');
        }

        $file = File::find($fileId);
        $ownsFile = $file && RegistryHasFile::where(['registry_id' => $user->registry_id, 'file_id' => $file->id])->exists();
        if (! $ownsFile || ! $file->isType(File::FILE_TYPE_USER_DECLARATION)) {
            throw new DeclarationException('file_id', 'Upload your signed declaration before submitting it.');
        }
        if ($file->status !== File::FILE_STATUS_PROCESSED) {
            throw new DeclarationException('file_id', 'Your signed declaration has not finished its virus scan.');
        }
        if (UserDeclarationSignature::where('file_id', $file->id)->exists()) {
            throw new DeclarationException('file_id', 'This file has already been used to sign a declaration.');
        }

        return DB::transaction(fn () => $this->createSealed($user, $declaration, $version, [
            'method' => UserDeclarationSignature::METHOD_UPLOAD,
            'file_id' => $file->id,
        ], $ip, $userAgent));
    }

    // ------------------------------------------------------------------ reading

    /**
     * The Custodians a User needs to (or chose to) sign for: those on the User's projects with a
     * published declaration, plus any they have signed. Ordered by Custodian name.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rowsForRegistry(Registry $registry): array
    {
        $projects = $this->projectsByCustodian($registry);
        $signatures = $this->latestSignatures($registry);

        $custodianIds = $projects->keys()->merge($signatures->keys())->unique()->values();

        return CustodianDeclaration::with(['custodian:id,name', 'currentVersion.file'])
            ->whereIn('custodian_id', $custodianIds)
            ->whereNotNull('current_version_id')
            ->get()
            ->filter(fn (CustodianDeclaration $d) => $d->custodian !== null)
            ->sortBy(fn (CustodianDeclaration $d) => Str::lower($d->custodian->name))
            ->map(fn (CustodianDeclaration $d) => $this->row($d, $projects->get($d->custodian_id, collect()), $signatures->get($d->custodian_id), false))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function detailForRegistry(Registry $registry, CustodianDeclaration $declaration): array
    {
        $declaration->loadMissing(['custodian:id,name', 'currentVersion.file']);

        return $this->row(
            $declaration,
            $this->projectsByCustodian($registry)->get($declaration->custodian_id, collect()),
            $this->latestSignatures($registry, $declaration->custodian_id)->get($declaration->custodian_id),
            true,
        );
    }

    /**
     * What a Custodian sees on a User's profile.
     *
     * @return array<string, mixed>
     */
    public function statusForCustodian(int $custodianId, Registry $registry): array
    {
        $declaration = CustodianDeclaration::with('currentVersion.file')->where('custodian_id', $custodianId)->first();
        $signature = $this->latestSignatures($registry, $custodianId)->get($custodianId);

        return [
            'status' => $signature?->status() ?? UserDeclarationSignature::STATUS_NOT_SIGNED,
            'declaration' => $declaration?->currentVersion?->toApiArray(),
            'signature' => $signature?->toApiArray(),
            'seal_valid' => $signature?->hasValidSeal(),
        ];
    }

    /**
     * A Custodian may see a User's declaration if the User is on one of its projects
     * or has chosen to sign its declaration.
     */
    public function custodianCanSee(int $custodianId, Registry $registry): bool
    {
        return CustodianHasProjectUser::where('custodian_id', $custodianId)
            ->whereHas('projectHasUser', fn ($q) => $q->where('user_digital_ident', $registry->digi_ident))
            ->exists()
            || UserDeclarationSignature::where(['custodian_id' => $custodianId, 'registry_id' => $registry->id])->exists();
    }

    /**
     * The evidence for a signature: the uploaded scan, or the generated certificate.
     * null when the file is missing, for the caller to turn into a 404.
     */
    public function downloadEvidence(UserDeclarationSignature $signature): ?StreamedResponse
    {
        $signature->loadMissing(['file', 'certificateFile']);
        $file = $signature->method === UserDeclarationSignature::METHOD_UPLOAD ? $signature->file : $signature->certificateFile;
        $disk = Storage::disk(config('speedi.system.scanning_filesystem_disk') . '_scanned');

        if (! $file || ! $disk->exists($file->path)) {
            return null;
        }

        return $disk->download($file->path, $file->name, ['Access-Control-Expose-Headers' => 'Content-Disposition']);
    }

    // ------------------------------------------------------------------ internals

    private function currentVersionOrFail(CustodianDeclaration $declaration)
    {
        $version = $declaration->currentVersion;
        if (! $version) {
            throw new DeclarationException('custodian_id', 'This Custodian has not published a declaration.');
        }

        return $version;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createSealed(User $user, CustodianDeclaration $declaration, $version, array $attributes, ?string $ip, ?string $userAgent): UserDeclarationSignature
    {
        $signedAt = Carbon::now()->startOfSecond();

        $signature = new UserDeclarationSignature(array_merge([
            'custodian_declaration_version_id' => $version->id,
            'custodian_id' => $declaration->custodian_id,
            'registry_id' => $user->registry_id,
            'user_id' => $user->id,
            'signed_name' => null,
            'file_id' => null,
            'signed_at' => $signedAt,
            'expires_at' => $declaration->validity_months ? $signedAt->copy()->addMonthsNoOverflow($declaration->validity_months) : null,
            'content_hash' => $version->content_hash,
            'ip_address' => $ip,
            'user_agent' => $userAgent === null ? null : Str::limit($userAgent, 500, ''),
        ], $attributes));
        $signature->seal = $this->seal->seal($signature->sealPayload());
        $signature->save();

        activity('user_declaration')
            ->causedBy($user)
            ->performedOn($user)
            ->event('user_declaration_signed')
            ->withProperties([
                'custodian_id' => $declaration->custodian_id,
                'version' => $version->version,
                'method' => $signature->method,
                'signature_id' => $signature->id,
            ])
            ->log('Signed User declaration');

        return $signature->load(['version.file', 'file']);
    }

    private function storeCertificate(UserDeclarationSignature $signature): File
    {
        $path = 'declarations/certificate_' . $signature->id . '_' . Str::uuid() . '.pdf';
        Storage::disk(config('speedi.system.scanning_filesystem_disk') . '_scanned')
            ->put($path, $this->renderer->certificate($signature));

        // Generated by the Registry itself, so it needs no virus scan.
        return File::create([
            'name' => 'user-declaration-certificate-' . $signature->id . '.pdf',
            'type' => File::FILE_TYPE_USER_DECLARATION_CERTIFICATE,
            'path' => $path,
            'status' => File::FILE_STATUS_PROCESSED,
        ]);
    }

    /**
     * @return Collection<int, Collection<int, array{id: int, title: string}>>
     */
    private function projectsByCustodian(Registry $registry): Collection
    {
        return CustodianHasProjectUser::with('projectHasUser.project:id,title')
            ->whereHas('projectHasUser', fn ($q) => $q->where('user_digital_ident', $registry->digi_ident))
            ->get(['id', 'custodian_id', 'project_has_user_id'])
            ->groupBy('custodian_id')
            ->map(fn (Collection $links) => $links
                // whereHas above guarantees projectHasUser; a soft-deleted project loads as null.
                ->map(fn ($link) => $link->projectHasUser->project)
                ->filter()
                ->unique('id')
                ->sortBy('title')
                ->map(fn ($project) => ['id' => $project->id, 'title' => $project->title])
                ->values());
    }

    /**
     * @return Collection<int, UserDeclarationSignature> keyed by custodian id
     */
    private function latestSignatures(Registry $registry, ?int $custodianId = null): Collection
    {
        return UserDeclarationSignature::with(['version.file', 'file'])
            ->where('registry_id', $registry->id)
            ->when($custodianId, fn ($q) => $q->where('custodian_id', $custodianId))
            ->latestPerCustodian()
            ->get()
            ->keyBy('custodian_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(CustodianDeclaration $declaration, Collection $projects, ?UserDeclarationSignature $signature, bool $withBody): array
    {
        return [
            'custodian' => ['id' => $declaration->custodian->id, 'name' => $declaration->custodian->name],
            'projects' => $projects->values()->all(),
            'declaration' => $declaration->currentVersion->toApiArray($withBody),
            'signature' => $signature?->toApiArray(),
            'status' => $signature?->status() ?? UserDeclarationSignature::STATUS_NOT_SIGNED,
        ];
    }

    private function collapse(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    private function normalise(string $name): string
    {
        return mb_strtolower($this->collapse($name));
    }
}
