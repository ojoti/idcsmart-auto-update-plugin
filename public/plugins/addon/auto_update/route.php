<?php
use think\facade\Route;

Route::group(DIR_ADMIN . '/v1/auto_update', function () {
    $controller = '\\addon\\auto_update\\controller\\AdminIndexController@';
    $params = ['_plugin' => 'auto_update', '_controller' => 'admin_index'];
    Route::get('status', $controller . 'status')->append($params + ['_action' => 'status']);
    Route::post('check', $controller . 'check')->append($params + ['_action' => 'check']);
    Route::put('settings', $controller . 'settings')->append($params + ['_action' => 'settings']);
})->middleware(\app\http\middleware\CheckAdmin::class)
    ->middleware(\app\http\middleware\ParamFilter::class);
