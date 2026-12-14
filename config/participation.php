<?php

return [
    // Local operational bound, independent of plans, purchased services or Core rights.
    'workspaces_per_tenant' => (int) env('AIBLUE_WORKSPACES_PER_TENANT', 100),
];
