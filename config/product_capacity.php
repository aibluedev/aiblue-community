<?php

return [
    'core.basic' => ['workspaces' => (int) env('AIBLUE_CORE_BASIC_WORKSPACES', 1), 'projects' => (int) env('AIBLUE_CORE_BASIC_PROJECTS', 5)],
    'core.plus' => ['workspaces' => (int) env('AIBLUE_CORE_PLUS_WORKSPACES', 5), 'projects' => (int) env('AIBLUE_CORE_PLUS_PROJECTS', 30)],
    'hosted.standard' => ['workspaces' => (int) env('AIBLUE_HOSTED_STANDARD_WORKSPACES', 1), 'projects' => (int) env('AIBLUE_HOSTED_STANDARD_PROJECTS', 3)],
    'hosted.pro' => ['workspaces' => (int) env('AIBLUE_HOSTED_PRO_WORKSPACES', 3), 'projects' => (int) env('AIBLUE_HOSTED_PRO_PROJECTS', 15)],
];
