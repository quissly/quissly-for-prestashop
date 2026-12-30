<?php

declare(strict_types=1);

namespace Quissly\PrestaShop\Events;

use Quissly\PrestaShop\Config;
use Quissly\PrestaShop\Platform\Shop;
use Quissly\PrestaShop\Sync\DbSyncStore;

/**
 * Tells Quissly that a store installed the plugin, turned it off or removed it (POST /v2beta/integrations/lifecycle),
 * which posts it in its team's Slack: the store's address, name and contact email, the email of
 * the admin who did it, and versions. Sent before the store is connected, so with Quissly's
 * integrations token (Config::INTEGRATIONS_TOKEN, not a secret) and no store key.
 *
 * The installation marks the store (state row STATE) and sends at the end of its request; when
 * Quissly does not take it, it is tried again an hour later. An update marks nothing. Turning off
 * and removing are told once, at the end of the request that did it, with no second try.
 *
 * marked(), due(), after(), days() and body() are pure (unit-tested).
 */
final class InstallNotice
{
    public const PATH = '/v2beta/integrations/lifecycle';
    public const PLATFORM = 'prestashop';
    public const INSTALLED = 'installed';
    public const TURNED_OFF = 'turned_off';
    public const REMOVED = 'removed';
    public const INVOICE = 'invoice_requested';
    /** {pending, tried_at, admin_email, installed_at} */
    public const STATE = 'install_notice';
    /** An invoice request Quissly has not taken yet: {pending, tried_at, admin_email, plan, price} */
    public const STATE_INVOICE = 'invoice_notice';
    public const RETRY = 3600;
    /** Quissly's limits, in characters. */
    private const FIELDS = [
        'shop'             => 255,
        'store_name'       => 255,
        'email'            => 255,
        'admin_email'     => 255,
        'version'          => 50,
        'platform_version' => 100,
        'php_version'      => 50,
        'country'          => 100,
        'language'         => 50,
    ];

    /** @return array{pending: bool, tried_at: int, admin_email: string, installed_at: int} */
    public static function marked(string $adminEmail, int $now): array
    {
        return ['pending' => true, 'tried_at' => 0, 'admin_email' => $adminEmail, 'installed_at' => $now];
    }

    /** @param array<string, mixed> $state the stored record */
    public static function due(array $state, int $now): bool
    {
        return !empty($state['pending']) && $now - (int) ($state['tried_at'] ?? 0) >= self::RETRY;
    }

    /**
     * The record after a try: done when Quissly took it, or said it never will (422).
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function after(array $state, int $status): array
    {
        // Done: the admin's email is not kept.
        return ($status >= 200 && $status < 300) || $status === 422
            ? ['pending' => false, 'installed_at' => (int) ($state['installed_at'] ?? 0)]
            : $state;
    }

    /**
     * Whole days since the installation, null when this store was installed before that was recorded.
     *
     * @param array<string, mixed> $state
     */
    public static function days(array $state, int $now): ?int
    {
        $at = (int) ($state['installed_at'] ?? 0);

        return $at > 0 ? max(0, intdiv($now - $at, 86400)) : null;
    }

    /**
     * A request to pay a plan by invoice: what the store says about itself, the plan and its price in words.
     *
     * @param array<string, mixed> $facts
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function invoiceBody(array $facts, array $request): array
    {
        return self::body($facts, self::INVOICE) + [
            'plan'  => mb_substr((string) ($request['plan'] ?? ''), 0, 255),
            'price' => mb_substr((string) ($request['price'] ?? ''), 0, 100),
        ];
    }

    /**
     * @param array<string, mixed> $facts
     * @return array<string, mixed>
     */
    public static function body(array $facts, string $event = self::INSTALLED, ?int $days = null): array
    {
        $body = ['platform' => self::PLATFORM, 'event' => $event, 'installed_days' => $days];
        foreach (self::FIELDS as $name => $limit) {
            $body[$name] = mb_substr((string) ($facts[$name] ?? ''), 0, $limit);
        }

        return $body;
    }

    /** @var array<string, mixed>|null what this request says goodbye with: {event, installed_at, facts} */
    private static $goodbye = null;

    /** The module was just installed: remember who did it, and send at the end of this request. */
    public static function mark(string $version): void
    {
        // PrestaShop's "Reset" uninstalls and installs in one request: not a new installation.
        if (self::$goodbye !== null && self::$goodbye['event'] === self::REMOVED) {
            $store = new DbSyncStore();
            $store->setState(self::STATE, ['pending' => false, 'installed_at' => self::$goodbye['installed_at']]);

            return;
        }
        (new DbSyncStore())->setState(self::STATE, self::marked(self::adminEmail(), time()));
        register_shutdown_function(static function () use ($version) {
            self::send(new DbSyncStore(), $version);
        });
    }

    /**
     * The merchant asks to pay a plan by invoice: Quissly's team sends it and switches the plan on by
     * hand, so they are told now, and again an hour later when this did not reach them.
     */
    public static function invoice(DbSyncStore $store, string $plan, string $price, string $version): void
    {
        $store->setState(self::STATE_INVOICE, ['plan' => $plan, 'price' => $price] + self::marked(self::adminEmail(), time()));
        self::sendInvoice($store, $version);
    }

    /** Send an invoice request when one is due. Never throws. */
    private static function sendInvoice(DbSyncStore $store, string $version): void
    {
        try {
            $request = (array) ($store->getState(self::STATE_INVOICE) ?? []);
            if (!self::due($request, time())) {
                return;
            }
            $request['tried_at'] = time();
            $store->setState(self::STATE_INVOICE, $request);
            $status = self::post(self::invoiceBody(self::facts($version, (string) ($request['admin_email'] ?? '')), $request));
            $store->setState(self::STATE_INVOICE, self::after($request, $status));
        } catch (\Throwable $e) {
            return;
        }
    }

    /** Send it, and an invoice request, when due. A few seconds at most each; never throws. */
    public static function send(DbSyncStore $store, string $version): void
    {
        self::sendInvoice($store, $version);
        try {
            $state = (array) ($store->getState(self::STATE) ?? []);
            if (!self::due($state, time())) {
                return;
            }
            // Before the call, so two requests at once send one notice.
            $state['tried_at'] = time();
            $store->setState(self::STATE, $state);
            $status = self::post(self::body(self::facts($version, (string) ($state['admin_email'] ?? ''))));
            $store->setState(self::STATE, self::after($state, $status));
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * The module is being turned off or removed: what to say is read now, while its data is there,
     * and sent at the end of the request if that is how it ended. Uninstalling also disables, and
     * "Reset" installs again. Never throws.
     */
    public static function goodbye(string $event, string $version): void
    {
        try {
            if (self::$goodbye !== null) {
                self::$goodbye['event'] = $event === self::REMOVED ? $event : self::$goodbye['event'];

                return;
            }
            $state = (array) ((new DbSyncStore())->getState(self::STATE) ?? []);
            self::$goodbye = [
                'event'        => $event,
                'installed_at' => (int) ($state['installed_at'] ?? 0),
                'facts'        => self::facts($version, self::adminEmail()),
            ];
            register_shutdown_function(static function () {
                self::sendGoodbye();
            });
        } catch (\Throwable $e) {
            return;
        }
    }

    private static function sendGoodbye(): void
    {
        try {
            $goodbye = (array) self::$goodbye;
            $db = \Db::getInstance();
            $id = (int) $db->getValue('SELECT `id_module` FROM `' . _DB_PREFIX_ . "module` WHERE `name` = 'quissly'", false);
            $on = $id > 0 && (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'module_shop` WHERE `id_module` = ' . $id, false) > 0;
            if ($on || ($goodbye['event'] === self::REMOVED && $id > 0)) {
                return;
            }
            self::post(self::body($goodbye['facts'], $goodbye['event'], self::days($goodbye, time())));
        } catch (\Throwable $e) {
            return;
        }
    }

    /** @param array<string, mixed> $body */
    private static function post(array $body): int
    {
        $answer = Shop::httpPost(5)(
            Config::BASE_URL . self::PATH,
            (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ['X-Platform: ' . self::PLATFORM, 'X-Integrations-Token: ' . Config::INTEGRATIONS_TOKEN]
        );

        return (int) ($answer['status'] ?? 0);
    }

    private static function adminEmail(): string
    {
        $context = \Context::getContext();

        return $context !== null && is_object($context->employee) ? (string) $context->employee->email : '';
    }

    /** @return array<string, string> */
    private static function facts(string $version, string $adminEmail): array
    {
        return [
            'shop'             => strtolower((string) preg_replace('/:\d+$/', '', (string) \Tools::getShopDomainSsl(false))),
            'store_name'       => (string) \Configuration::get('PS_SHOP_NAME'),
            'email'            => (string) \Configuration::get('PS_SHOP_EMAIL'),
            'admin_email'      => $adminEmail,
            'version'          => $version,
            'platform_version' => _PS_VERSION_,
            'php_version'      => PHP_VERSION,
            'country'          => (string) \Country::getIsoById((int) \Configuration::get('PS_COUNTRY_DEFAULT')),
            'language'         => Shop::mainLanguage(),
        ];
    }

    private function __construct()
    {
    }
}
