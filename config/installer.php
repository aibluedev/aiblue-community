<?php

return [
    // Private durable installation state; never inferred from a database outage.
    'path' => storage_path('app/installer'),
];
