<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Declarations\SignUserDeclarationRequest;
use App\Http\Traits\Responses;
use App\Models\CustodianDeclaration;
use App\Models\Registry;
use App\Models\UserDeclarationSignature;
use App\Services\Declarations\DeclarationPdfRenderer;
use App\Services\Declarations\UserDeclarationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * A User's view of User declarations: what they need to sign, signing, and downloads.
 * See docs/ARCHITECTURE/user-declarations.md.
 */
class UserDeclarationController extends Controller
{
    use Responses;

    public function __construct(
        private readonly UserDeclarationService $service,
        private readonly DeclarationPdfRenderer $renderer,
    ) {
    }

    /**
     * @OA\Get(
     *      path="/api/v1/declarations/available",
     *      operationId="userDeclarationAvailable",
     *      x={"internal"="true"},
     *      summary="UserDeclaration@available",
     *      description="Enabled Custodians that have published a User declaration (for pre-signing).",
     *      tags={"UserDeclarations"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Response(response=200, description="Success",
     *          @OA\JsonContent(
     *              @OA\Property(property="message", type="string", example="success"),
     *              @OA\Property(property="data", type="array", @OA\Items(
     *                  @OA\Property(property="custodian_id", type="integer"),
     *                  @OA\Property(property="custodian_name", type="string"),
     *                  @OA\Property(property="type", type="string", enum={"embedded", "pdf"})
     *              ))
     *          )
     *      )
     * )
     */
    public function available(Request $request): JsonResponse
    {
        $rows = CustodianDeclaration::with(['custodian:id,name,enabled', 'currentVersion:id,type'])
            ->whereNotNull('current_version_id')
            ->whereHas('custodian', fn ($q) => $q->where('enabled', 1))
            ->get()
            ->sortBy(fn (CustodianDeclaration $d) => Str::lower($d->custodian->name))
            ->map(fn (CustodianDeclaration $d) => [
                'custodian_id' => $d->custodian_id,
                'custodian_name' => $d->custodian->name,
                'type' => $d->currentVersion->type,
            ])
            ->values();

        return $this->OKResponse($rows);
    }

    /**
     * @OA\Get(
     *      path="/api/v1/declarations/{custodianId}/download",
     *      operationId="userDeclarationDownload",
     *      x={"internal"="true"},
     *      summary="UserDeclaration@download",
     *      description="The Custodian's current declaration as a PDF: generated from the text (embedded) or the Custodian's own file (pdf).",
     *      tags={"UserDeclarations"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Parameter(name="custodianId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Response(response=200, description="The PDF", @OA\MediaType(mediaType="application/pdf")),
     *      @OA\Response(response=404, description="No declaration")
     * )
     */
    public function download(Request $request, int $custodianId): Response
    {
        $declaration = CustodianDeclaration::with(['custodian', 'currentVersion.file'])->where('custodian_id', $custodianId)->first();
        $version = $declaration?->currentVersion;
        if (! $version) {
            return $this->NotFoundResponse();
        }

        $fileName = Str::slug($declaration->custodian->name) . '-user-declaration-v' . $version->version . '.pdf';

        if ($version->type === CustodianDeclaration::TYPE_PDF) {
            $disk = Storage::disk(config('speedi.system.scanning_filesystem_disk') . '_scanned');
            if (! $version->file || ! $disk->exists($version->file->path)) {
                return $this->NotFoundResponse();
            }

            return $disk->download($version->file->path, $fileName, ['Access-Control-Expose-Headers' => 'Content-Disposition']);
        }

        return response($this->renderer->declaration($declaration->custodian, $version), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ]);
    }

    /**
     * @OA\Get(
     *      path="/api/v1/registries/{registryId}/declarations",
     *      operationId="userDeclarationIndex",
     *      x={"internal"="true"},
     *      summary="UserDeclaration@index",
     *      description="The User's declarations: Custodians on their projects with a declaration, plus any they pre-signed.",
     *      tags={"UserDeclarations"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Parameter(name="registryId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Response(response=200, description="Success",
     *          @OA\JsonContent(
     *              @OA\Property(property="message", type="string", example="success"),
     *              @OA\Property(property="data", type="array", @OA\Items(
     *                  @OA\Property(property="custodian", type="object", @OA\Property(property="id", type="integer"), @OA\Property(property="name", type="string")),
     *                  @OA\Property(property="projects", type="array", @OA\Items(@OA\Property(property="id", type="integer"), @OA\Property(property="title", type="string"))),
     *                  @OA\Property(property="declaration", ref="#/components/schemas/CustodianDeclarationVersion"),
     *                  @OA\Property(property="signature", ref="#/components/schemas/UserDeclarationSignature", nullable=true),
     *                  @OA\Property(property="status", type="string", enum={"signed", "expired", "not_signed"})
     *              ))
     *          )
     *      ),
     *      @OA\Response(response=403, description="Not this User")
     * )
     */
    public function index(Request $request, int $registryId): JsonResponse
    {
        if (! Gate::allows('viewForRegistry', [CustodianDeclaration::class, $registryId])) {
            return $this->ForbiddenResponse();
        }

        $registry = Registry::find($registryId);

        return $registry ? $this->OKResponse($this->service->rowsForRegistry($registry)) : $this->NotFoundResponse();
    }

    /**
     * @OA\Get(
     *      path="/api/v1/registries/{registryId}/declarations/{custodianId}",
     *      operationId="userDeclarationShow",
     *      x={"internal"="true"},
     *      summary="UserDeclaration@show",
     *      description="One Custodian's declaration for the User, including the current text.",
     *      tags={"UserDeclarations"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Parameter(name="registryId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Parameter(name="custodianId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Response(response=200, description="Success"),
     *      @OA\Response(response=403, description="Not this User"),
     *      @OA\Response(response=404, description="No declaration")
     * )
     */
    public function show(Request $request, int $registryId, int $custodianId): JsonResponse
    {
        if (! Gate::allows('viewForRegistry', [CustodianDeclaration::class, $registryId])) {
            return $this->ForbiddenResponse();
        }

        $registry = Registry::find($registryId);
        $declaration = CustodianDeclaration::where('custodian_id', $custodianId)->whereNotNull('current_version_id')->first();
        if (! $registry || ! $declaration) {
            return $this->NotFoundResponse();
        }

        return $this->OKResponse($this->service->detailForRegistry($registry, $declaration));
    }

    /**
     * @OA\Post(
     *      path="/api/v1/registries/{registryId}/declarations/{custodianId}/sign",
     *      operationId="userDeclarationSign",
     *      x={"internal"="true"},
     *      summary="UserDeclaration@sign",
     *      description="Sign the Custodian's current declaration: type your name (embedded) or submit an uploaded, scanned copy (pdf).",
     *      tags={"UserDeclarations"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Parameter(name="registryId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Parameter(name="custodianId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\RequestBody(required=true,
     *          @OA\JsonContent(
     *              @OA\Property(property="signed_name", type="string", example="Jane Doe", description="embedded: must match the profile name"),
     *              @OA\Property(property="file_id", type="integer", description="pdf: a processed user_declaration file linked to the registry")
     *          )
     *      ),
     *      @OA\Response(response=201, description="Signed",
     *          @OA\JsonContent(
     *              @OA\Property(property="message", type="string", example="success"),
     *              @OA\Property(property="data", ref="#/components/schemas/UserDeclarationSignature")
     *          )
     *      ),
     *      @OA\Response(response=400, description="Invalid argument(s)"),
     *      @OA\Response(response=403, description="Only the User may sign"),
     *      @OA\Response(response=404, description="No declaration")
     * )
     */
    public function sign(SignUserDeclarationRequest $request, int $registryId, int $custodianId): JsonResponse
    {
        if (! Gate::allows('sign', [CustodianDeclaration::class, $registryId])) {
            return $this->ForbiddenResponse();
        }

        $declaration = CustodianDeclaration::with('currentVersion')->where('custodian_id', $custodianId)->whereNotNull('current_version_id')->first();
        if (! $declaration) {
            return $this->NotFoundResponse();
        }

        $user = $request->user();
        $signature = $request->filled('file_id')
            ? $this->service->signUpload($user, $declaration, (int) $request->input('file_id'), $request->ip(), $request->userAgent())
            : $this->service->signTyped($user, $declaration, (string) $request->input('signed_name'), $request->ip(), $request->userAgent());

        return $this->CreatedResponse($signature->toApiArray());
    }

    /**
     * @OA\Get(
     *      path="/api/v1/registries/{registryId}/declaration_signatures/{signatureId}/download",
     *      operationId="userDeclarationDownloadSignature",
     *      x={"internal"="true"},
     *      summary="UserDeclaration@downloadSignature",
     *      description="Download the User's own certificate of signing (typed) or signed scan (upload).",
     *      tags={"UserDeclarations"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Parameter(name="registryId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Parameter(name="signatureId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Response(response=200, description="The file", @OA\MediaType(mediaType="application/pdf")),
     *      @OA\Response(response=403, description="Not this User"),
     *      @OA\Response(response=404, description="Not found")
     * )
     */
    public function downloadSignature(Request $request, int $registryId, int $signatureId): Response
    {
        if (! Gate::allows('viewForRegistry', [CustodianDeclaration::class, $registryId])) {
            return $this->ForbiddenResponse();
        }

        $signature = UserDeclarationSignature::with(['file', 'certificateFile'])
            ->where('registry_id', $registryId)
            ->find($signatureId);

        $file = $signature ? $this->service->evidenceFile($signature) : null;
        if (! $file) {
            return $this->NotFoundResponse();
        }

        return Storage::disk(config('speedi.system.scanning_filesystem_disk') . '_scanned')
            ->download($file->path, $file->name, ['Access-Control-Expose-Headers' => 'Content-Disposition']);
    }
}
