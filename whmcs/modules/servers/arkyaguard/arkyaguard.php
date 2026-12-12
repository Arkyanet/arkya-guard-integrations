<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/autoload.php';
require_once __DIR__ . '/src/ModuleError.php';
require_once __DIR__ . '/src/Lang.php';
require_once __DIR__ . '/src/Store.php';
require_once __DIR__ . '/src/Module.php';

use ArkyaGuard\Whmcs\Module;

function arkyaguard_MetaData()
{
    return Module::metaData();
}

function arkyaguard_ConfigOptions()
{
    return Module::configOptions();
}

function arkyaguard_TestConnection(array $params)
{
    return Module::testConnection($params);
}

function arkyaguard_CreateAccount(array $params)
{
    return Module::createAccount($params);
}

function arkyaguard_SuspendAccount(array $params)
{
    return Module::suspendAccount($params);
}

function arkyaguard_UnsuspendAccount(array $params)
{
    return Module::unsuspendAccount($params);
}

function arkyaguard_TerminateAccount(array $params)
{
    return Module::terminateAccount($params);
}

function arkyaguard_ChangePackage(array $params)
{
    return Module::changePackage($params);
}

function arkyaguard_ClientArea(array $params)
{
    return Module::clientArea($params);
}

function arkyaguard_AdminServicesTabFields(array $params)
{
    return Module::adminServicesTabFields($params);
}

function arkyaguard_UsageUpdate(array $params)
{
    return Module::usageUpdate($params);
}
