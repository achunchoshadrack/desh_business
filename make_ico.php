<?php
// Minimal 32x32 BMP-based ICO - simplest valid format
$src = imagecreatefrompng('C:\laragon\www\desh_business\logo.png');
$w = imagesx($src); $h = imagesy($src);
$sz = 32;
$dst = imagecreatetruecolor($sz, $sz);
imagecopyresampled($dst, $src, 0, 0, 0, 0, $sz, $sz, $w, $h);

// Build BMP pixel data (24-bit, no alpha, bottom-up)
$rowSize = (($sz * 24 + 31) / 32) * 4;
$imageSize = $rowSize * $sz;
$maskSize = (($sz + 31) / 32) * 4 * $sz;
$dibSize = 40;
$totalSize = $dibSize + $imageSize + $maskSize;

// ICONDIR
$ico = pack('vvv', 0, 1, 1);
// ICONDIRENTRY
$ico .= pack('CCCCvvvV', $sz, $sz, 0, 0, 1, 24, $totalSize, 22);
// BITMAPINFOHEADER
$ico .= pack('VllvvVllVl', $dibSize, $sz, $sz * 2, 1, 24, 0, $imageSize, 0, 0, 0);
// Pixel data (BGR, bottom-up)
for ($y = $sz - 1; $y >= 0; $y--) {
    for ($x = 0; $x < $sz; $x++) {
        $rgb = imagecolorat($dst, $x, $y);
        $r = ($rgb >> 16) & 0xFF;
        $g = ($rgb >> 8) & 0xFF;
        $b = $rgb & 0xFF;
        $ico .= chr($b) . chr($g) . chr($r);
    }
    $pad = $rowSize - $sz * 3;
    $ico .= str_repeat("\0", $pad);
}
// AND mask (all zeros = opaque)
$ico .= str_repeat("\0", $maskSize);

file_put_contents('C:\laragon\www\desh_business\logo.ico', $ico);
imagedestroy($dst);
imagedestroy($src);
echo "ICO created: " . strlen($ico) . " bytes\n";
