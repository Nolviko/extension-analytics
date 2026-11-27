<?php

declare(strict_types=1);

/*
 * Nolviko Analytics extension (2026-11-26, PLG-05a): the forum's own statistics without outside services or
 * cookies. A small page script sends one beacon per page view; finished days are rolled up without cron.
 */

use Doctrine\DBAL\Connection;
use Nolviko\Core\Container\Lazy;
use Nolviko\Core\Extensions\ExtensionContext;
use Nolviko\Core\Extensions\ExtensionProvider;
use Nolviko\Core\Http\CspNonce;
use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\RouteDefinition;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Session\Session;
use Nolviko\Core\View\SafeHtml;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Admin\Http\AdminSession;
use Nolviko\Modules\Admin\Infrastructure\DbalAdminAudit;
use Nolviko\Modules\Permissions\Domain\PermissionDefinition;
use Nolviko\Modules\Permissions\Domain\PermissionType;
use Nolviko\Modules\Users\Http\RequestSubject;
use NolvikoExt\Analytics\AdminHandler;
use NolvikoExt\Analytics\BeaconHandler;
use NolvikoExt\Analytics\Settings;
use NolvikoExt\Analytics\Store;
use NolvikoExt\Analytics\Tracker;

require_once __DIR__ . '/Settings.php';
require_once __DIR__ . '/Tracker.php';
require_once __DIR__ . '/BotCheck.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/BeaconHandler.php';
require_once __DIR__ . '/AdminHandler.php';

return new class implements ExtensionProvider {
    public function register(ExtensionContext $context): void
    {
        $directory = $context->storage();
        $tables = [];
        $locals = ['hits', 'days', 'hours', 'pages', 'referrers', 'bots', 'views', 'hour_visitors', 'entries'];
        foreach ($locals as $local) {
            $tables[$local] = $context->table($local);
        }
        $context->service(
            'nolviko.analytics.store',
            static fn(Connection $db): Store => new Store($db, $tables),
            [Connection::class],
        );
        $context->service(
            'nolviko.analytics.script',
            static fn(Router $router, CspNonce $nonce): SafeHtml
                => Tracker::script(
                    $router->generate('nolviko.analytics.hit'),
                    $nonce->value,
                    Settings::load($directory)->data['respect_dnt'],
                ),
            [Router::class, CspNonce::class],
        );
        $script = $context->lazy('nolviko.analytics.script');
        // The same script for every guest: guest pages stay in the render cache.
        $context->slot('layout.body.end', static fn(array $slot): SafeHtml => $script(), true);

        $context->permission(new PermissionDefinition('nolviko.analytics.count', PermissionType::Bool, default: true));
        $context->permission(new PermissionDefinition('nolviko.analytics.manage', PermissionType::Bool, default: true));
        $context->route(
            new RouteDefinition('nolviko.analytics.hit', '/ext/nolviko/analytics/hit', ['GET']),
            'nolviko.analytics.count',
            static fn(Closure $store, Closure $subjects): BeaconHandler => new BeaconHandler(
                Settings::load($directory),
                $store,
                $subjects,
                $directory,
            ),
            [new Lazy('nolviko.analytics.store'), new Lazy(RequestSubject::class)],
        );
        $context->route(
            new RouteDefinition(
                AdminHandler::ROUTE,
                '/ext/nolviko/analytics/admin',
                ['GET', 'POST'],
                requiresHttps: true,
            ),
            'nolviko.analytics.manage',
            static fn(
                MessageTranslator $translator,
                TemplateRenderer $views,
                RequestSubject $subjects,
                AdminSession $admin,
                CsrfTokens $csrf,
                Router $router,
                Session $session,
                Connection $db,
                ErrorResponder $errors,
                Closure $store,
            ): AdminHandler => new AdminHandler(
                $translator,
                $views,
                $subjects,
                $admin,
                $csrf,
                $router,
                $session,
                new DbalAdminAudit($db),
                $errors,
                static fn(): Settings => Settings::load($directory),
                $store,
            ),
            [
                MessageTranslator::class, TemplateRenderer::class, RequestSubject::class, AdminSession::class,
                CsrfTokens::class, Router::class, Session::class, Connection::class, ErrorResponder::class,
                new Lazy('nolviko.analytics.store'),
            ],
        );
        $context->adminPage(AdminHandler::ROUTE);
    }
};
