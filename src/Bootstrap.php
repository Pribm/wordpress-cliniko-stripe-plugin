<?php
namespace App;

use ActionScheduler;
use App\Admin\PluginFacade;
use App\Debug\Runtime as DebugRuntime;
use App\Service\BookingFormTemplateCache;
use App\Service\PatientService;
use App\Service\PatientLinkService;
use App\Support\NextendRedirectCompatibility;
use App\Support\PatientDataRedirect;
use App\Support\ShortcodeConnectionNotice;
use App\Support\UltimateMemberDependency;



if (!defined('ABSPATH')) exit;

use App\Routes\ApiRoutes;
use App\Routes\ManagedApiRoutes;

class Bootstrap {
    public static function init() {
        DebugRuntime::init();
        UltimateMemberDependency::init();
        if (!UltimateMemberDependency::isActive()) {
            return;
        }
        PatientDataRedirect::init();
        ShortcodeConnectionNotice::init();
        NextendRedirectCompatibility::init();

        PatientService::registerHooks();
        PatientLinkService::registerHooks();
        add_action('wpfc_delete_cache', [BookingFormTemplateCache::class, 'invalidate']);
        add_action('update_option_wp_cliniko_api_key', [BookingFormTemplateCache::class, 'invalidate'], 10, 0);
        add_action('delete_option_wp_cliniko_api_key', [BookingFormTemplateCache::class, 'invalidate'], 10, 0);

        new ApiRoutes();
        new ManagedApiRoutes();
        PluginFacade::init();
    }
}
