<?php

namespace App\Services\Declarations;

use App\Models\Custodian;
use App\Models\CustodianDeclarationVersion;
use App\Models\UserDeclarationSignature;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Renders User declaration PDFs with dompdf. Templates escape all Custodian and User text
 * and dompdf's remote resource loading stays off, so declaration text can't pull in content.
 */
class DeclarationPdfRenderer
{
    /**
     * The blank declaration for a User to read, or print, sign and scan.
     */
    public function declaration(Custodian $custodian, CustodianDeclarationVersion $version): string
    {
        return $this->render('pdf.user-declaration', [
            'custodian' => $custodian,
            'version' => $version,
        ]);
    }

    /**
     * The certificate of signing for a typed (embedded) signature.
     */
    public function certificate(UserDeclarationSignature $signature): string
    {
        $signature->loadMissing(['version', 'custodian', 'user']);

        return $this->render('pdf.user-declaration-certificate', [
            'signature' => $signature,
            'custodian' => $signature->custodian,
            'version' => $signature->version,
            'user' => $signature->user,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(string $view, array $data): string
    {
        return Pdf::loadView($view, $data)
            ->setPaper('a4')
            ->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'isFontSubsettingEnabled' => true])
            ->output();
    }
}
