<?php

declare(strict_types=1);

/* Az oldal sablonja helyett: a kiszolgáló által átadott változók, a megjelenítéstől függetlenül ellenőrizhetők. */
echo json_encode(array_diff_key($__data, ['currentUser' => 1]), JSON_THROW_ON_ERROR);
