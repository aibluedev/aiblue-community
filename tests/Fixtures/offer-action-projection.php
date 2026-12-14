<?php

use App\Platform\Commerce\OfferActionProjection;

// Read-only unit bridge; no framework, authority, store, DB, credentials or transaction.
require dirname(__DIR__, 2).'/app/Platform/Commerce/OfferActionProjection.php';
$raw = stream_get_contents(STDIN, 65537);
if (! is_string($raw) || strlen($raw) > 65536) {
    exit(2);
}
$input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
$result = OfferActionProjection::admit($input['offer'], $input['mode'], $input['at']);
echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
