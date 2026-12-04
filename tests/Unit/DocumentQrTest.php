<?php

namespace Controlink\Templates\Tests\Unit;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Common\Mode;
use BaconQrCode\Encoder\ByteMatrix;
use BaconQrCode\Encoder\QrCode;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use Controlink\Templates\Codes\CodeImageGenerator;
use Controlink\Templates\Codes\DocumentQr;
use Controlink\Templates\Tests\TestCase;
use Zxing\QrReader;

/**
 * The QR a document prints follows the AT's «Especificações Técnicas do Código QR»,
 * ponto 2: ECC «M», type Byte, version 9 at least, margin of 0.25 cm.
 */
class DocumentQrTest extends TestCase
{
    /** All in the Alphanumeric alphabet: bacon would have picked Alphanumeric on its own. */
    private const AT_MESSAGE = 'A:123456789*B:999999990*C:PT*D:FT*E:N*F:20261204*G:FT A/1*H:JJ7K5T2M-1*I1:PT*I7:100.00*I8:23.00*N:23.00*O:123.00*Q:AB+/*R:9999';

    public function test_a_document_qr_is_level_m_byte_and_at_least_version_9(): void
    {
        $qr = DocumentQr::encode('A:1*B:2', 30.0)['qr'];

        $this->assertSame(ErrorCorrectionLevel::M(), $qr->getErrorCorrectionLevel());
        $this->assertSame(Mode::BYTE(), $qr->getMode());
        $this->assertSame(9, $qr->getVersion()->getVersionNumber());
        $this->assertSame(53, $qr->getMatrix()->getWidth());
    }

    public function test_alphanumeric_only_content_is_still_byte_mode(): void
    {
        $qr = DocumentQr::encode(self::AT_MESSAGE, 30.0)['qr'];

        $this->assertSame(Mode::BYTE(), $qr->getMode());
        $this->assertGreaterThanOrEqual(9, $qr->getVersion()->getVersionNumber());
    }

    public function test_a_content_longer_than_version_9_takes_a_higher_version(): void
    {
        $qr = DocumentQr::encode(str_repeat('A:123456789*', 20), 40.0)['qr'];

        $this->assertGreaterThan(9, $qr->getVersion()->getVersionNumber());
        $this->assertSame(ErrorCorrectionLevel::M(), $qr->getErrorCorrectionLevel());
    }

    public function test_the_symbol_decodes_back_to_its_content(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('gd is needed to rasterise the symbol.');
        }

        foreach ([self::AT_MESSAGE, 'A:123456789*Q:ab1c*Ç'] as $content) {
            $this->assertSame($content, $this->read(DocumentQr::encode($content, 30.0)['qr']));
        }
    }

    public function test_the_margin_is_at_least_a_quarter_centimetre_and_never_under_4_modules(): void
    {
        // 30 mm with 53 modules: 6 modules each side, 30 / 65 * 6 = 2.77 mm (5 would be 2.40 mm).
        $this->assertSame(6, DocumentQr::margin(53, 30.0, 2.5));
        $this->assertGreaterThanOrEqual(2.5, 6 * 30.0 / 65);
        $this->assertLessThan(2.5, 5 * 30.0 / 63);

        // A big code reaches 0.25 cm with fewer modules, but never fewer than 4.
        $this->assertSame(CodeImageGenerator::QR_QUIET_ZONE, DocumentQr::margin(53, 100.0, 2.5));
    }

    public function test_the_injected_slot_is_the_document_qr(): void
    {
        $html = (new CodeImageGenerator)->inject(
            '<img data-tpl-type="code-slot" data-tpl-binding="qr" style="width:30mm;height:30mm">',
            ['qr' => self::AT_MESSAGE],
            ['qr' => ['type' => 'qr']],
        );

        ['qr' => $qr, 'margin' => $margin] = DocumentQr::encode(self::AT_MESSAGE, 30.0);
        $expected = (new ImageRenderer(new RendererStyle(120, $margin), new SvgImageBackEnd))->render($qr);

        $this->assertSame(1, preg_match('/src="data:image\/svg\+xml;base64,([^"]+)"/', $html, $m));
        $this->assertSame($expected, base64_decode($m[1]));
    }

    public function test_the_level_and_minimum_version_follow_the_config(): void
    {
        config(['templates.qr.error_correction' => 'Q', 'templates.qr.min_version' => 12]);

        $qr = DocumentQr::encode('A:1', 30.0)['qr'];

        $this->assertSame(ErrorCorrectionLevel::Q(), $qr->getErrorCorrectionLevel());
        $this->assertSame(12, $qr->getVersion()->getVersionNumber());
    }

    /** Draws the matrix 8 pixels per module with a 4-module quiet zone, and reads it back. */
    private function read(QrCode $qr): ?string
    {
        /** @var ByteMatrix $matrix */
        $matrix = $qr->getMatrix();
        $scale  = 8;
        $side   = ($matrix->getWidth() + 8) * $scale;
        $image  = imagecreatetruecolor($side, $side);
        $white  = imagecolorallocate($image, 255, 255, 255);
        $black  = imagecolorallocate($image, 0, 0, 0);

        imagefill($image, 0, 0, $white);

        for ($y = 0; $y < $matrix->getHeight(); $y++) {
            for ($x = 0; $x < $matrix->getWidth(); $x++) {
                if ($matrix->get($x, $y) === 1) {
                    imagefilledrectangle($image, ($x + 4) * $scale, ($y + 4) * $scale, ($x + 5) * $scale - 1, ($y + 5) * $scale - 1, $black);
                }
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'qr-').'.png';
        imagepng($image, $path);

        try {
            $text = (new QrReader($path))->text();

            return is_string($text) ? $text : null;
        } finally {
            @unlink($path);
        }
    }
}
