<?php

return [
    // Existing installations keep PT; fresh CLI setup can explicitly select another shipped enabled locale.
    'default_locale' => env('AIBLUE_INSTALLER_LOCALE', 'pt_BR'),
];
