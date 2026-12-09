<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Declarations\UpdateCustodianDeclarationRequest;
use App\Http\Traits\Responses;
use App\Models\Custodian;
use App\Models\CustodianDeclaration;
use App\Models\Registry;
use App\Models\UserDeclarationSignature;
use App\Services\Declarations\CustodianDeclarationService;
use App\Services\Declarations\UserDeclarationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * A Custodian's User declaration: its configuration, and the signatures of the Users it can see.
 * See docs/ARCHITECTURE/user-declarations.md.
 */
class CustodianDeclarationController extends Controller
{
    use Responses;

    public function __construct(
        private readonly CustodianDeclarationService $declarations,
        private readonly UserDeclarationService $signatures,
    ) {
    }

    /**
     * @OA\Get(
     *      path="/api/v1/custodians/{custodianId}/declaration",
     *      operationId="custodianDeclarationShow",
     *      x={"internal"="true"},
     *      summary="CustodianDeclaration@show",
     *      description="The Custodian's User declaration settings and current version. data is null when not configured.",
     *      tags={"UserDeclarations"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Parameter(name="custodianId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Response(response=200, description="Success",
     *          @OA\JsonContent(
     *              @OA\Property(property="message", type="string", example="success"),
     *              @OA\Property(property="data", ref="#/components/schemas/CustodianDeclaration", nullable=true)
     *          )
     *      ),
     *      @OA\Response(response=403, description="Not a member of this Custodian")
     * )
     */
    public function show(Request $request, int $custodianId): JsonResponse
    {
        if (! Gate::allows('viewByCustodian', [CustodianDeclaration::class, $custodianId])) {
            return $this->ForbiddenResponse();
        }

        $declaration = CustodianDeclaration::where('custodian_id', $custodianId)->first();

        return $this->OKResponse($declaration ? $this->declarations->toApiArray($declaration) : null);
    }

    /**
     * @OA\Put(
     *      path="/api/v1/custodians/{custodianId}/declaration",
     *      operationId="custodianDeclarationUpdate",
     *      x={"internal"="true"},
     *      summary="CustodianDeclaration@update",
     *      description="Save the User declaration. A new version is created only when the type, text or PDF changes. CUSTODIAN_ADMIN only.",
     *      tags={"UserDeclarations"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Parameter(name="custodianId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\RequestBody(required=true,
     *          @OA\JsonContent(
     *              required={"type", "validity_months", "requires_manual_check"},
     *              @OA\Property(property="type", type="string", enum={"embedded", "pdf"}),
     *              @OA\Property(property="body", type="string", description="Required for embedded"),
     *              @OA\Property(property="file_id", type="integer", description="Required for pdf: a processed custodian_declaration file"),
     *              @OA\Property(property="validity_months", type="integer", nullable=true, enum={6, 12, 24, 36}),
     *              @OA\Property(property="requires_manual_check", type="boolean")
     *          )
     *      ),
     *      @OA\Response(response=200, description="Success",
     *          @OA\JsonContent(
     *              @OA\Property(property="message", type="string", example="success"),
     *              @OA\Property(property="data", ref="#/components/schemas/CustodianDeclaration")
     *          )
     *      ),
     *      @OA\Response(response=400, description="Invalid argument(s)"),
     *      @OA\Response(response=403, description="Not a CUSTODIAN_ADMIN of this Custodian")
     * )
     */
    public function update(UpdateCustodianDeclarationRequest $request, int $custodianId): JsonResponse
    {
        if (! Gate::allows('updateByCustodian', [CustodianDeclaration::class, $custodianId])) {
            return $this->ForbiddenResponse();
        }

        $declaration = $this->declarations->save($custodianId, $request->validated(), $request->user());

        activity('user_declaration')
            ->causedBy($request->user())
            ->performedOn(Custodian::findOrFail($custodianId))
            ->event('user_declaration_configured')
            ->withProperties([
                'version' => $declaration->currentVersion?->version,
                'type' => $declaration->currentVersion?->type,
                'validity_months' => $declaration->validity_months,
                'requires_manual_check' => $declaration->requires_manual_check,
            ])
            ->log('Updated User declaration');

        return $this->OKResponse($this->declarations->toApiArray($declaration));
    }

    /**
     * @OA\Get(
     *      path="/api/v1/custodians/{custodianId}/registries/{registryId}/declaration",
     *      operationId="custodianDeclarationShowForRegistry",
     *      x={"internal"="true"},
     *      summary="CustodianDeclaration@showForRegistry",
     *      description="A User's signature status for this Custodian. The User must be on one of the Custodian's projects or have signed its declaration.",
     *      tags={"UserDeclarations"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Parameter(name="custodianId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Parameter(name="registryId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Response(response=200, description="Success",
     *          @OA\JsonContent(
     *              @OA\Property(property="message", type="string", example="success"),
     *              @OA\Property(property="data", type="object",
     *                  @OA\Property(property="status", type="string", enum={"signed", "expired", "not_signed"}),
     *                  @OA\Property(property="declaration", ref="#/components/schemas/CustodianDeclarationVersion", nullable=true),
     *                  @OA\Property(property="signature", ref="#/components/schemas/UserDeclarationSignature", nullable=true),
     *                  @OA\Property(property="seal_valid", type="boolean", nullable=true)
     *              )
     *          )
     *      ),
     *      @OA\Response(response=403, description="Forbidden"),
     *      @OA\Response(response=404, description="Not found")
     * )
     */
    public function showForRegistry(Request $request, int $custodianId, int $registryId): JsonResponse
    {
        if (! Gate::allows('viewByCustodian', [CustodianDeclaration::class, $custodianId])) {
            return $this->ForbiddenResponse();
        }

        $registry = Registry::find($registryId);
        if (! $registry) {
            return $this->NotFoundResponse();
        }

        if (! $this->signatures->custodianCanSee($custodianId, $registry)) {
            return $this->ForbiddenResponse();
        }

        return $this->OKResponse($this->signatures->statusForCustodian($custodianId, $registry));
    }

    /**
     * @OA\Get(
     *      path="/api/v1/custodians/{custodianId}/declaration_signatures/{signatureId}/download",
     *      operationId="custodianDeclarationDownloadSignature",
     *      x={"internal"="true"},
     *      summary="CustodianDeclaration@downloadSignature",
     *      description="Download a User's certificate of signing (typed) or signed scan (upload).",
     *      tags={"UserDeclarations"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Parameter(name="custodianId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Parameter(name="signatureId", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Response(response=200, description="The file", @OA\MediaType(mediaType="application/pdf")),
     *      @OA\Response(response=403, description="Forbidden"),
     *      @OA\Response(response=404, description="Not found")
     * )
     */
    public function downloadSignature(Request $request, int $custodianId, int $signatureId): Response
    {
        if (! Gate::allows('viewByCustodian', [CustodianDeclaration::class, $custodianId])) {
            return $this->ForbiddenResponse();
        }

        $signature = UserDeclarationSignature::with(['file', 'certificateFile'])
            ->where('custodian_id', $custodianId)
            ->find($signatureId);

        return $signature ? self::streamSignatureFile($signature) : $this->NotFoundResponse();
    }

    /**
     * The evidence file for a signature: the uploaded scan, or the generated certificate.
     */
    public static function streamSignatureFile(UserDeclarationSignature $signature): Response
    {
        $file = $signature->method === UserDeclarationSignature::METHOD_UPLOAD ? $signature->file : $signature->certificateFile;
        $disk = Storage::disk(config('speedi.system.scanning_filesystem_disk') . '_scanned');

        if (! $file || ! $disk->exists($file->path)) {
            return response()->json(['message' => 'not found', 'data' => null], 404);
        }

        return $disk->download($file->path, $file->name, ['Access-Control-Expose-Headers' => 'Content-Disposition']);
    }
}
