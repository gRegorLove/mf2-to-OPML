<?php

declare(strict_types=1);

namespace GregorMorrill\Mf2toOPML;

/**
 * Function to call Mf2toOPML::convert()
 */
function convert(
    string $url
) {
    $Mf2toOPML = new Mf2toOPML($url, $lang, $charset);
    return $Mf2toOPML->convert();
}

