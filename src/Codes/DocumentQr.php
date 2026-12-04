<?php

namespace Controlink\Templates\Codes;

use BaconQrCode\Common\BitArray;
use BaconQrCode\Common\CharacterSetEci;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Common\Mode;
use BaconQrCode\Common\Version;
use BaconQrCode\Encoder\ByteMatrix;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Encoder\MatrixUtil;
use BaconQrCode\Encoder\QrCode;
use ReflectionMethod;
use RuntimeException;

/**
 * The QR a document prints (not a label): error correction, mode, minimum version and
 * quiet zone set from `templates.qr`, by default the AT's «Especificações Técnicas do
 * Código QR», ponto 2: ECC «M», type Byte, version 9 at least, a 0.25 cm margin.
 *
 * `bacon/bacon-qr-code` picks the mode from the content and offers no way to ask for
 * Byte: a content made only of digits, capitals and `$%*+-./: ` comes out Alphanumeric.
 * The AT message is exactly that alphabet except for the 4 hash characters, so about one
 * document in eight would get an Alphanumeric QR. This builds the symbol as
 * `Encoder::encode()` does, with the mode fixed to Byte and the version raised to the
 * minimum, reusing the library's own private steps so that the bits, the error
 * correction and the mask are still the library's.
 */
final class DocumentQr
{
    /**
     * @return array{qr: QrCode, margin: int} the symbol, and the quiet zone in modules
     */
    public static function encode(string $content, float $sizeMm): array
    {
        $config = (array) config('templates.qr', []);
        $level  = self::level((string) ($config['error_correction'] ?? 'M'));
        $min    = max(1, min(40, (int) ($config['min_version'] ?? 9)));
        $qr     = self::byteMode($content, $level, $min, 'utf-8');

        return ['qr' => $qr, 'margin' => self::margin($qr->getMatrix()->getWidth(), $sizeMm, (float) ($config['margin_mm'] ?? 2.5))];
    }

    /**
     * Quiet zone in whole modules: never under the 4 the QR standard asks for, and wide
     * enough that it measures at least `$marginMm` once the image fills `$sizeMm`.
     *
     * With `q` modules on each side the module is `size / (width + 2q)` mm, so the zone
     * is `q * size / (width + 2q)`; solving for `q` gives `margin * width / (size - 2 * margin)`.
     */
    public static function margin(int $width, float $sizeMm, float $marginMm): int
    {
        $standard = CodeImageGenerator::QR_QUIET_ZONE;

        if ($marginMm <= 0 || $sizeMm <= 2 * $marginMm) {
            return $standard;
        }

        return max($standard, (int) ceil($marginMm * $width / ($sizeMm - 2 * $marginMm) - 1e-9));
    }

    public static function byteMode(string $content, ErrorCorrectionLevel $level, int $minVersion, string $encoding): QrCode
    {
        if ($content === '') {
            throw new RuntimeException('A QR code needs content.');
        }

        $mode       = Mode::BYTE();
        $headerBits = new BitArray;

        // As Encoder::encode(): an ECI segment for any encoding other than its default.
        if (strcasecmp($encoding, Encoder::DEFAULT_BYTE_MODE_ENCODING) !== 0) {
            $eci = CharacterSetEci::getCharacterSetEciByName($encoding);

            if ($eci !== null) {
                self::call('appendEci', $eci, $headerBits);
            }
        }

        self::call('appendModeInfo', $mode, $headerBits);

        $dataBits = new BitArray;
        self::call('appendBytes', $content, $mode, $dataBits, $encoding);

        $provisional = self::call('chooseVersion', $headerBits->getSize() + $mode->getCharacterCountBits(Version::getVersionForNumber(1)) + $dataBits->getSize(), $level);
        $version     = self::call('chooseVersion', $headerBits->getSize() + $mode->getCharacterCountBits($provisional) + $dataBits->getSize(), $level);

        if ($version->getVersionNumber() < $minVersion) {
            $version = Version::getVersionForNumber($minVersion);
        }

        $bits = new BitArray;
        $bits->appendBitArray($headerBits);
        self::call('appendLengthInfo', $dataBits->getSizeInBytes(), $version, $mode, $bits);
        $bits->appendBitArray($dataBits);

        $ecBlocks     = $version->getEcBlocksForLevel($level);
        $numDataBytes = $version->getTotalCodewords() - $ecBlocks->getTotalEcCodewords();

        self::call('terminateBits', $numDataBytes, $bits);

        $finalBits = self::call('interleaveWithEcBytes', $bits, $version->getTotalCodewords(), $numDataBytes, $ecBlocks->getNumBlocks());

        $dimension   = $version->getDimensionForVersion();
        $matrix      = new ByteMatrix($dimension, $dimension);
        $maskPattern = self::call('chooseMaskPattern', $finalBits, $level, $version, $matrix);

        MatrixUtil::buildMatrix($finalBits, $level, $version, $maskPattern, $matrix);

        return new QrCode($mode, $level, $version, $maskPattern, $matrix);
    }

    private static function level(string $name): ErrorCorrectionLevel
    {
        return match (strtoupper($name)) {
            'L'     => ErrorCorrectionLevel::L(),
            'M'     => ErrorCorrectionLevel::M(),
            'Q'     => ErrorCorrectionLevel::Q(),
            'H'     => ErrorCorrectionLevel::H(),
            default => throw new RuntimeException("Unknown QR error correction level: {$name}"),
        };
    }

    /** One of `Encoder`'s private static steps; a renamed step fails here, loudly, and in the tests. */
    private static function call(string $method, mixed ...$arguments): mixed
    {
        return (new ReflectionMethod(Encoder::class, $method))->invoke(null, ...$arguments);
    }
}
