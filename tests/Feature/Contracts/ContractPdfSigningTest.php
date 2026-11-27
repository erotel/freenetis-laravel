<?php

namespace Tests\Feature\Contracts;

use App\Domains\Contracts\Pdf\PdfService;
use App\Models\Setting;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Tests\DatabaseTestCase;

/**
 * Podpis PDF smlouvy certifikátem poskytovatele (PFX). Bez knihovny TCPDF se
 * smlouvy tiše ukládaly nepodepsané („Class "TCPDF" not found").
 */
class ContractPdfSigningTest extends DatabaseTestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $f) @unlink($f);
        parent::tearDown();
    }

    private function tmp(string $suffix): string
    {
        return $this->files[] = sys_get_temp_dir() . '/pdfsign-' . bin2hex(random_bytes(4)) . $suffix;
    }

    public function test_pdf_se_podepise_certifikatem_poskytovatele(): void
    {
        $pass = \Tests\Support\Fake::secret('pfx');
        $key  = openssl_pkey_new(['private_key_bits' => 2048]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'Char Poskytovatel'], $key), null, $key, 1);
        $pfx  = $this->tmp('.pfx');
        openssl_pkcs12_export_to_file($cert, $pfx, $key, $pass);
        Setting::set('pdf_sign_cert', $pfx);
        Setting::set('pdf_sign_pass', $pass);

        $unsigned = $this->tmp('.pdf');
        $mpdf = new Mpdf(['tempDir' => sys_get_temp_dir()]);
        $mpdf->WriteHTML('<h1>Smlouva</h1><p>Strana 1</p>');
        $mpdf->AddPage();
        $mpdf->WriteHTML('<p>Strana 2</p>');
        $mpdf->Output($unsigned, Destination::FILE);

        $signed = $this->tmp('.pdf');
        $sign = new \ReflectionMethod(PdfService::class, 'signPdf');
        $this->assertTrue($sign->invoke(app(PdfService::class), $unsigned, $signed), 'podpis selhal — viz laravel.log');

        $pdf = (string) file_get_contents($signed);
        $this->assertStringContainsString('/ByteRange', $pdf);
        $this->assertStringContainsString('/adbe.pkcs7.detached', $pdf);

        if (is_executable('/usr/bin/pdfsig')) {
            exec('/usr/bin/pdfsig ' . escapeshellarg($signed) . ' 2>&1', $out);
            $out = implode("\n", $out);
            $this->assertStringContainsString('Char Poskytovatel', $out);
            $this->assertStringContainsString('Signature is Valid', $out);
        }
    }
}
