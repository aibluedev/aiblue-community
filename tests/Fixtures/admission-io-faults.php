<?php

// Loaded only by the affected tests in separate PHP processes.

namespace App\Platform\AI {
    function preg_split(string $pattern, string $subject, int $limit = -1, int $flags = 0): array|false
    {
        return false;
    }
}

namespace App\Platform\Installation {
    function imagecolorallocatealpha(\GdImage $image, int $red, int $green, int $blue, int $alpha): int|false
    {
        return false;
    }
}

namespace App\Platform\Modules {
    function hash_file(string $algorithm, string $filename, bool $binary = false): string|false
    {
        return false;
    }
}
