<?php declare(strict_types=1);

namespace TaxApiDhl\WordPress;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Table;
use Taxmod\WordPress\Draw\SelectMarkup;
use TaxApiDhl\Core\Api\Environment;

/**
 * The «DHL» tab parts: server and key (Access), the probe (Settings) and the «How to connect» box. Returns their HTML
 * (CD-8); the modeller wraps them in its form and draws Save, Test connection and Delete (D-981). The key is never shown.
 */
final class SettingsScreen
{
    public function __construct(private readonly StoredAccess $access)
    {
    }

    public function credentials(): string
    {
        if ($this->access->fromConstants()) {
            return '<p>' . esc_html(sprintf(
                /* translators: %s: sandbox or production */
                __('Set in wp-config.php (TAXDHL_API_KEY), server: %s. This takes precedence over the fields.', 'taxapidhl'),
                $this->access->environment()->value
            )) . '</p>' . (StoredAccess::vaultAvailable() ? $this->portokasseFields() : '');
        }

        if (! StoredAccess::vaultAvailable()) {
            return '<p>' . esc_html__('This Taxonomy Modeller has no vault yet (0.1.31 or later), so the key can only be defined in wp-config.php:', 'taxapidhl') . '</p>'
                . '<pre>' . esc_html("define('TAXDHL_API_KEY', '…');\ndefine('TAXDHL_ENVIRONMENT', 'sandbox'); // or 'production'") . '</pre>';
        }

        $html = '<p>' . esc_html__('The API key of your app in the DHL developer portal (developer.dhl.com → My Apps). It is stored encrypted.', 'taxapidhl') . '</p>';

        if ($this->access->keyBroken()) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('The stored API key no longer opens — the salts in wp-config.php changed. Enter it again.', 'taxapidhl') . '</p></div>';
        }

        $current = $this->access->environment();
        $environments = [Environment::Sandbox->value => __('Sandbox (sample data, for the connection test)', 'taxapidhl'), Environment::Production->value => __('Production (real shipments)', 'taxapidhl')];

        $html .= ListPage::settings([
            ['label' => __('Server', 'taxapidhl'), 'control' => SelectMarkup::of('taxapidhl_environment', $environments, $current->value, false, attributes: ['id' => 'taxapidhl-environment']), 'for' => 'taxapidhl-environment'],
            ['label' => __('API key', 'taxapidhl'), 'control' => ListPage::field(InputKind::Secret, 'taxapidhl_api_key', '', ['id' => 'taxapidhl-api-key', 'size' => 40, 'placeholder' => $this->access->hasStoredKey() ? __('stored — leave empty to keep it', 'taxapidhl') : '']), 'for' => 'taxapidhl-api-key'],
        ]);

        $html .= $this->portokasseFields();
        $last = get_option(Plugin::LAST_CHECK);

        if (is_array($last) && isset($last['at'])) {
            $html .= '<p>' . esc_html(sprintf(
                /* translators: 1: date, 2: sandbox or production, 3: result */
                __('Last test %1$s (%2$s): %3$s', 'taxapidhl'),
                (string) $last['at'],
                (string) ($last['environment'] ?? ''),
                (string) ($last['message'] ?? '')
            )) . '</p>';
        }

        return $html;
    }

    /** @param list<array{ok: bool, text: string}> $notices */
    public function fields(array $notices): string
    {
        $html = '';

        foreach ($notices as $notice) {
            $html .= '<div class="notice ' . ($notice['ok'] ? 'notice-success' : 'notice-error') . ' inline"><p>' . esc_html($notice['text']) . '</p></div>';
        }

        $calls = Tracker::callsToday();
        $html .= '<p class="description">' . esc_html(sprintf(
            /* translators: 1: calls today, 2: daily budget */
            __('DHL calls today: %1$d of %2$d.', 'taxapidhl'),
            $calls['calls'],
            Tracker::DAILY_BUDGET
        )) . '</p>';
        // D-1435: one setting for every carrier module; it is saved with the tab.
        $html .= ListPage::settings([[
            'label'   => __('Minimum gap for the tracking status (DHL and GLS), hours', 'taxapidhl'),
            'control' => ListPage::field(InputKind::Number, 'taxapidhl_fresh_hours', (string) Tracker::freshHours(), ['id' => 'taxapidhl-fresh-hours', 'min' => 0, 'max' => 168, 'step' => 1]),
            'hint'    => __('A tracking status younger than this is not asked again; delivered parcels never.', 'taxapidhl'),
            'for'     => 'taxapidhl-fresh-hours',
        ]]);

        return $html . ($this->access->apiKey() === null ? '' : $this->probe()) . $this->portokasse();
    }

    /** Internetmarke (step 1 of the label plan): app secret and Portokasse login, the secrets never shown again. */
    private function portokasseFields(): string
    {
        $shown = (new StoredPortokasse($this->access))->shown();
        $kept = __('stored — leave empty to keep it', 'taxapidhl');

        return '<h3>' . esc_html__('Internetmarke (Portokasse)', 'taxapidhl') . '</h3>'
            . '<p>' . esc_html__('For letter postage. The app needs the API «Post DE Internetmarke»; secret and password are stored encrypted. For tests use a developer Portokasse — its stamps print «Muster».', 'taxapidhl') . '</p>'
            . ListPage::settings([
                self::inputRow('im_client_id', __('Client ID (API key)', 'taxapidhl'), 'text', $shown['client_id'], __('empty — the API key above', 'taxapidhl')),
                self::inputRow('im_client_secret', __('Client secret', 'taxapidhl'), 'password', '', $shown['has_secret'] ? $kept : ''),
                self::inputRow('im_username', __('Portokasse user (e-mail)', 'taxapidhl'), 'text', $shown['username'], ''),
                self::inputRow('im_password', __('Portokasse password', 'taxapidhl'), 'password', '', $shown['has_password'] ? $kept : ''),
            ]);
    }

    /** @return array{label: string, control: string, for: string} a row of {@see ListPage::settings()} */
    private static function inputRow(string $name, string $label, string $type, string $value, string $placeholder): array
    {
        return [
            'label'   => $label,
            'control' => ListPage::field($type === 'password' ? InputKind::Secret : InputKind::Line, 'taxapidhl_' . $name, $value, ['id' => 'taxapidhl-' . $name, 'size' => 40, 'placeholder' => $placeholder]),
            'for'     => 'taxapidhl-' . $name,
        ];
    }

    /** The Portokasse probe: balance and print formats, label printers first. Buys nothing. */
    private function portokasse(): string
    {
        $html = \Taxmod\WordPress\Admin\Screen::title(__('Portokasse (probe, nothing is bought)', 'taxapidhl'));

        if ((new StoredPortokasse($this->access))->access() !== null) {
            // D-1500: the Configuration page has one toolbar (Save); a section's own act stands in its section.
            $html .= '<p>' . ListPage::button(__('Check Portokasse', 'taxapidhl'), '', false, '', '', 'taxapidhl-portokasse') . '</p>';
        }

        $last = get_option(Plugin::LAST_PORTOKASSE);

        if (! is_array($last) || ! isset($last['at'])) {
            return $html;
        }

        $html .= '<p>' . esc_html(sprintf(
            /* translators: 1: user, 2: balance with its currency, 3: date */
            __('%1$s: balance %2$s (read %3$s)', 'taxapidhl'),
            (string) ($last['user'] ?? ''),
            ListPage::money(((int) ($last['balance'] ?? 0)) / 100, 'EUR'),
            ListPage::date((string) $last['at'], true) ?: (string) $last['at']
        )) . ((string) ($last['notice'] ?? '') === '' ? '' : ' ' . esc_html((string) $last['notice'])) . '</p>';

        $rows = [];

        foreach (is_array($last['formats'] ?? null) ? $last['formats'] : [] as $format) {
            $format = is_array($format) ? $format : [];
            $rows[] = [
                esc_html((string) ($format['id'] ?? '')),
                esc_html((string) ($format['name'] ?? '')),
                esc_html((string) ($format['type'] ?? '')),
                esc_html(ListPage::number((float) ($format['width'] ?? 0)) . ' × ' . ListPage::number((float) ($format['height'] ?? 0))),
                empty($format['address']) ? '–' : '✓',
            ];
        }

        return $html . Table::plain([[__('ID', 'taxapidhl')], [__('Print format', 'taxapidhl')], [__('Type', 'taxapidhl')], [__('Size (mm)', 'taxapidhl')], [__('Address', 'taxapidhl')]], $rows, '', 'taxmod-max-60em');
    }

    /** A form of its own, tied by `form=` to the probe form in the footer, because the tab itself sits inside the modeller's form (D-981). */
    private function probe(): string
    {
        $html = \Taxmod\WordPress\Admin\Screen::title(__('Track a shipment (probe, nothing is written)', 'taxapidhl'))
            . '<p>' . ListPage::field(InputKind::Line, 'tracking', '', ['form' => 'taxapidhl-probe', 'size' => 30, 'placeholder' => __('Tracking number', 'taxapidhl')]) . ' '
            . SelectMarkup::of('service', SelectMarkup::ordered(array_combine(\TaxApiDhl\Core\Api\TrackingClient::SERVICES, \TaxApiDhl\Core\Api\TrackingClient::SERVICES)), null, true, 'taxapidhl-probe', nothingWord: __('Service: automatic', 'taxapidhl')) . ' '
            . ListPage::field(InputKind::Line, 'postal_code', '', ['form' => 'taxapidhl-probe', 'size' => 8, 'placeholder' => __('Recipient postcode', 'taxapidhl')]) . ' '
            . ListPage::button(__('Track', 'taxapidhl'), '', false, '', '', 'taxapidhl-probe') . '</p>';

        $last = get_option(Plugin::LAST_PROBE);

        if (! is_array($last) || ! is_array($last['summary'] ?? null)) {
            return $html;
        }

        $summary = $last['summary'];
        $html .= '<p>' . esc_html(sprintf(
            /* translators: 1: tracking number, 2: service, 3: stage, 4: status, 5: date read */
            __('%1$s (%2$s): stage %3$s — %4$s (read %5$s)', 'taxapidhl'),
            (string) ($summary['tracking_number'] ?? ''),
            (string) ($last['service'] ?? ''),
            (string) ($summary['stage'] ?? ''),
            (string) ($summary['status'] ?? ''),
            (string) ($last['at'] ?? '')
        )) . '</p>';

        $rows = [];

        foreach (is_array($last['events'] ?? null) ? $last['events'] : [] as $event) {
            $event = is_array($event) ? $event : [];
            $rows[] = [esc_html((string) ($event['at'] ?? '')), esc_html((string) ($event['code'] ?? '')), esc_html((string) ($event['text'] ?? '')), esc_html((string) ($event['place'] ?? ''))];
        }

        return $html . Table::plain([[__('Time', 'taxapidhl')], [__('Code', 'taxapidhl')], [__('Event', 'taxapidhl')], [__('Place', 'taxapidhl')]], $rows, '', 'taxmod-max-60em');
    }

    /** The probes' own forms, printed after the modeller's page so they do not nest in the tab's form. */
    public static function probeForms(): void
    {
        $page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';

        // D-1741 (09.12.2026): the tab may stand on a logistics page; the modeller says whether it drew it.
        $shown = method_exists(\Taxmod\WordPress\Admin\SettingsScreen::class, 'shows') && \Taxmod\WordPress\Admin\SettingsScreen::shows(Plugin::TAB);

        if ((! $shown && ($page !== 'taxmod-settings' || $tab !== Plugin::TAB)) || ! current_user_can(Plugin::CAPABILITY)) {
            return;
        }

        foreach (['taxapidhl-probe' => Plugin::PROBE, 'taxapidhl-portokasse' => Plugin::PORTOKASSE] as $id => $action) {
            print '<form id="' . esc_attr($id) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
                . '<input type="hidden" name="action" value="' . esc_attr($action) . '">'
                . wp_nonce_field($action, '_wpnonce', false, false) . '</form>';
        }
    }

    /** The steps of the «How to connect» box the modeller draws beside the tab (D-963), escaped. */
    public static function guide(): string
    {
        $steps = [
            __('Sign in at developer.dhl.com and create an app with the API «Shipment Tracking – Unified». Start with the sandbox: it is granted at once.', 'taxapidhl'),
            __('Copy the API key of the app (My Apps → app → Show key). Never post it in a chat. The API secret is not needed for tracking.', 'taxapidhl'),
            __('Choose «Sandbox», enter the key, save and click «Test connection». If the test says the web server cannot reach DHL, your host blocks outgoing calls — applying for production is then pointless.', 'taxapidhl'),
            __('When the test works, request production access for the app in the portal. Once granted, switch the server to «Production» and test again.', 'taxapidhl'),
            __('Optional, for letter postage: add «Post DE Internetmarke» to the app, enter its client secret and your Portokasse login below the key, save and click «Check Portokasse». For tests ask it-csp@deutschepost.de to turn a second Portokasse into a developer Portokasse.', 'taxapidhl'),
            __('Use «Track» to look at one real shipment. Other modules (eBay shipping) ask this module per tracking number; at most 200 calls a day, only when the shipping page asks for fresh data («Refresh», run in the background), and not again while the last answer is younger than the hours set below.', 'taxapidhl'),
        ];

        return '<ol>' . implode('', array_map(static fn (string $step): string => '<li>' . esc_html($step) . '</li>', $steps)) . '</ol>';
    }
}
