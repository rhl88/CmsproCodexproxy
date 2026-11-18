<?php

use Illuminate\Support\Facades\Route;

// 后台管理路由（前缀 admin/cmspro/codexproxy，已挂 web + codexproxy.force_json + codexproxy.permission 中间件）

// 控制面板
Route::get('/', 'IndexController@index');
Route::get('/statistics', 'IndexController@statistics');

// 账号管理
Route::get('/accounts', 'AccountController@index');
Route::get('/accounts/list', 'AccountController@list');
Route::get('/accounts/create', 'AccountController@create');
Route::post('/accounts', 'AccountController@store');
// 精确路径路由必须先于 {id} 通配路由注册（Laravel 先注册先匹配）
Route::post('/accounts/import', 'AccountController@import');
Route::post('/accounts/test-all', 'AccountController@testAll');
Route::post('/accounts/refresh-usage-all', 'AccountController@refreshUsageAll');
Route::get('/accounts/{id}/edit', 'AccountController@edit')->where('id', '[0-9]+');
Route::put('/accounts/{id}', 'AccountController@update')->where('id', '[0-9]+');
Route::delete('/accounts/{id}', 'AccountController@destroy')->where('id', '[0-9]+');
Route::post('/accounts/{id}/test', 'AccountController@test')->where('id', '[0-9]+');
Route::post('/accounts/{id}/refresh-usage', 'AccountController@refreshUsage')->where('id', '[0-9]+');
Route::put('/accounts/{id}/priority', 'AccountController@setPriority')->where('id', '[0-9]+');

// 代理 IP 池管理
Route::get('/proxy-ips', 'ProxyIpController@index');
Route::get('/proxy-ips/list', 'ProxyIpController@list');
Route::get('/proxy-ips/create', 'ProxyIpController@create');
Route::post('/proxy-ips', 'ProxyIpController@store');
Route::delete('/proxy-ips/batch', 'ProxyIpController@batchDestroy');
Route::post('/proxy-ips/import', 'ProxyIpController@import');
Route::post('/proxy-ips/test-all', 'ProxyIpController@testAll');
Route::post('/proxy-ips/check-all', 'ProxyIpController@checkAll');
Route::get('/proxy-ips/{id}/edit', 'ProxyIpController@edit')->where('id', '[0-9]+');
Route::put('/proxy-ips/{id}', 'ProxyIpController@update')->where('id', '[0-9]+');
Route::delete('/proxy-ips/{id}', 'ProxyIpController@destroy')->where('id', '[0-9]+');
Route::post('/proxy-ips/{id}/test', 'ProxyIpController@test')->where('id', '[0-9]+');
Route::post('/proxy-ips/{id}/check', 'ProxyIpController@checkHealth')->where('id', '[0-9]+');

// 模型管理
Route::get('/models', 'ModelController@index');
Route::get('/models/list', 'ModelController@list');
Route::get('/models/{id}/edit', 'ModelController@edit')->where('id', '[0-9]+');
Route::post('/models/refresh', 'ModelController@refresh');
Route::put('/models/{id}/toggle', 'ModelController@toggle')->where('id', '[0-9]+');
Route::put('/models/{id}', 'ModelController@update')->where('id', '[0-9]+');
Route::get('/models/{id}/test', 'ModelController@test')->where('id', '[0-9]+');
Route::post('/models/{id}/test-chat', 'ModelController@testChat')->where('id', '[0-9]+');

// 配置管理
Route::get('/setting', 'SettingController@index');
Route::post('/setting', 'SettingController@save');

// 调用日志
Route::get('/logs', 'LogController@index');
Route::get('/logs/list', 'LogController@list');
Route::get('/logs/{id}', 'LogController@show')->where('id', '[0-9]+');
Route::delete('/logs/clear', 'LogController@clear');
