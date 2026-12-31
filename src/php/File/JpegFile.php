<?php

namespace CropTool\File;

use Imagick;
use pastuhov\Command\Command;

class JpegFile extends File implements FileInterface
{
    static public function readMetadata($path)
    {
        $exif = @exif_read_data($path, 'IFD0');
        $orientation = (isset($exif) && isset($exif['Orientation'])) ? intval($exif['Orientation']) : 0;

        $image = new Imagick($path);
        $sf = explode(',', $image->getImageProperty('jpeg:sampling-factor'));
        $samplingFactor = $sf[0];

        switch ($orientation) {
            case Imagick::ORIENTATION_UNDEFINED:    // 0
            case Imagick::ORIENTATION_TOPLEFT:      // 1 : no rotation
            case Imagick::ORIENTATION_BOTTOMRIGHT:  // 3 : 180 deg
                $width = $image->getImageWidth();
                $height = $image->getImageHeight();
                break;

            case Imagick::ORIENTATION_RIGHTTOP:     // 6 : 90 deg CW
            case Imagick::ORIENTATION_LEFTBOTTOM:   // 8 : 90 deg CCW
                $width = $image->getImageHeight();
                $height = $image->getImageWidth();
                break;

            default:
                throw new \RuntimeException('Unsupported EXIF orientation "' . $orientation . '"');
        }

        $image->destroy();

        return [
            'width' => $width,
            'height' => $height,
            'orientation' => $orientation,
            'samplingFactor' => $samplingFactor,
        ];
    }

    /**
     * A precise crop keeps the pixels in their stored orientation (the crop
     * coordinates are translated to it), so the result is only shown upright
     * if the EXIF Orientation tag survives. ImageMagick rewrites that tag from
     * its own idea of the orientation, and when its EXIF parser fails on a
     * slightly malformed block (e.g. zeroed IFD0 entries) it thinks it is
     * Undefined and writes 0 - turning the crop sideways. PHP's EXIF reader,
     * which readMetadata() and the crop coordinates rely on, still finds the
     * tag, so fall back to that.
     */
    static public function saveImage($im, $destPath, $srcPath)
    {
        if ($im->getImageOrientation() === Imagick::ORIENTATION_UNDEFINED) {
            $exif = @exif_read_data($srcPath, 'IFD0');
            $orientation = isset($exif['Orientation']) ? intval($exif['Orientation']) : 0;
            if ($orientation > Imagick::ORIENTATION_TOPLEFT) {
                $im->setImageOrientation($orientation);
            }
        }

        return parent::saveImage($im, $destPath, $srcPath);
    }

    public function crop($srcPath, $destPath, $method, $coords, $rotation, $brightness, $contrast, $saturation, $flipHorizontal = false, $flipVertical = false)
    {
        if ($method === 'precise') {
            parent::crop($srcPath, $destPath, $method, $coords, $rotation, $brightness, $contrast, $saturation, $flipHorizontal, $flipVertical);
            return;
        }

        if ($brightness != 0 || $contrast != 0 || $saturation != 0) {
            throw new \RuntimeException('Filters not supported for lossless crop.');
        }

        // Lossless
        $dim = $coords['width'] . 'x' . $coords['height'] . '+' . $coords['x'] .'+' . $coords['y'];

        // Mirroring both ways is the same as a half turn, and folding it in saves
        // a pass.
        if ($flipHorizontal && $flipVertical) {
            $rotation = ($rotation + 180) % 360;
            $flipHorizontal = false;
            $flipVertical = false;
        }
        $flipDirection = $flipHorizontal ? 'horizontal' : ($flipVertical ? 'vertical' : null);

        $rotate = '';
        if ($rotation) {
            if (!in_array($rotation, [90, 180, 270])) {
                throw new \RuntimeException('Rotation angle for lossless crop must be 90, 180 or 270.');
            }

            $rotate = '-rotate ' . $rotation;
        }

        // jpegtran applies one transformation per run, so the mirror is a second
        // pass over the cropped result.
        $croppedPath = $flipDirection ? $destPath . '.flip.jpg' : $destPath;
        Command::exec(escapeshellarg($this->pathToJpegTran) . ' -copy all ' . $rotate . ' -crop {dim} {src} > {dest}', [
            'src' => $srcPath,
            'dest' => $croppedPath,
            'dim' => $dim,
        ]);

        if ($flipDirection) {
            Command::exec(escapeshellarg($this->pathToJpegTran) . ' -copy all -flip {direction} {src} > {dest}', [
                'src' => $croppedPath,
                'dest' => $destPath,
                'direction' => $flipDirection,
            ]);
            @unlink($croppedPath);
        }
    }
}
