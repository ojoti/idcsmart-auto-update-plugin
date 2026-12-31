<?php
return [[
    'title' => 'auth_auto_update',
    'parent' => 'auth_system_configuration_system_configuration',
    'description' => '自动更新',
    'child' => [
        [
            'title' => 'auth_auto_update_view',
            'description' => '查看更新状态和记录',
            'url' => 'index',
            'auth_rule' => ['addon\auto_update\controller\AdminIndexController::status'],
        ],
        [
            'title' => 'auth_auto_update_check',
            'description' => '立即检测',
            'auth_rule' => ['addon\auto_update\controller\AdminIndexController::check'],
        ],
        [
            'title' => 'auth_auto_update_manage',
            'description' => '管理自动更新策略',
            'auth_rule' => ['addon\auto_update\controller\AdminIndexController::settings'],
        ],
    ],
]];
