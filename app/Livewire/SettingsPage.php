<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Models\AlarmLog;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DevicePresenceSnooze;
use App\Models\NotificationDelivery;
use App\Models\Setting;
use App\Models\UserGroup;
use App\Services\AdvertisedRelays;
use App\Services\AppriseNotifications;
use App\Services\DeviceEnrollment;
use App\Services\MailSettings;
use App\Services\OidcService;
use App\Services\RelayLimits;
use App\Services\ServerLink;
use App\Support\ClientLink;
use App\Support\IceServers;
use App\Support\LoginEmailVerification;
use App\Support\Monitoring;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

class SettingsPage extends Component
{
    use AuthorizesConsole;

    // Active settings tab — held server-side so it survives the Livewire morph
    // after a save (Bootstrap's JS tab state would reset on re-render).
    #[Url(except: 'server')]
    public string $tab = 'server';

    public string $idServer = '';

    public string $relayServer = '';

    public string $publicKey = '';

    public int $onlineWindow = 60;

    public string $rdgenUrl = '';

    public string $clientUrlScheme = '';

    /** Whether the sign-in page links to the published client downloads. */
    public bool $downloadsOnLogin = true;

    public int $logRetentionDays = 365;

    public bool $requireDeviceApproval = false;

    /** Approve a pending device when its client signs in with a user account (issue #95). */
    public bool $autoApproveSignedIn = false;

    public bool $newDevicesIncomingOnly = false;

    public bool $webClientWebRtc = true;

    public string $webClientIceServers = '';

    /** Device group every first-seen device lands in; 0 = none (issue #97). */
    public int $defaultDeviceGroupId = 0;

    public bool $serverIpMatch = false;

    /** Who may use the ID server (issue #81): ServerLink::MODE_OPEN or MODE_APPROVED. */
    public string $serverAccessMode = ServerLink::MODE_OPEN;

    public bool $twoFactorRequired = false;

    public bool $twoFactorRequiredAdmins = false;

    /** @var array<int, array{address: string, geo: string}> */
    public array $relayServers = [];

    /** Relays the bundled ID server hands to clients now (#181); null when it does not answer or runs elsewhere. */
    public ?array $relaysLive = null;

    /** Bandwidth limits of the bundled relay (#128), in Mb/s, minutes and percent. */
    public array $relayLimits = RelayLimits::DEFAULTS;

    /** What the running relay reports; null when it does not answer. */
    public ?array $relayLive = null;

    /** Saved limits differ from what the relay runs (it was restored, or edited by hand). */
    public bool $relayLimitsDrift = false;

    /** Outcome of the last relay save: '', 'applied' or 'pending'. */
    public string $relayLimitsResult = '';

    // ---- Single sign-on (PLAN D3) ----------------------------------------

    public bool $oidcEnabled = false;

    public string $oidcDiscoveryUrl = '';

    public string $oidcPublicBaseUrl = '';

    public string $oidcClientId = '';

    /** Write-only. Left blank on load; a blank value on save keeps the stored secret. */
    public string $oidcClientSecret = '';

    /** Whether a secret is already stored, so the UI can say so without revealing it. */
    public bool $oidcClientSecretSet = false;

    public string $oidcScopes = '';

    public string $oidcButtonLabel = '';

    public string $oidcNewUserPolicy = 'deny';

    public bool $oidcDefaultAdmin = false;

    public int $oidcDefaultGroupId = 0;

    public string $oidcAllowedDomains = '';

    /** Opt-in strictness: refuse unless the provider asserts email_verified. */
    public bool $oidcRequireVerifiedEmail = false;

    public bool $oidcLogoutEnabled = false;

    public bool $oidcDisableLocalLogin = false;

    public string $oidcTestMessage = '';

    public bool $oidcTestOk = false;

    // ---- Outbound email / SMTP (PLAN D1) ---------------------------------

    public bool $smtpEnabled = false;

    public string $smtpHost = '';

    public int $smtpPort = 587;

    public string $smtpEncryption = 'starttls';

    public string $smtpUsername = '';

    public bool $smtpSkipCertCheck = false;

    /** Write-only. Left blank on load; a blank value on save keeps the stored password. */
    public string $smtpPassword = '';

    /** Whether a password is already stored, so the UI can say so without revealing it. */
    public bool $smtpPasswordSet = false;

    public string $smtpFromAddress = '';

    public string $smtpFromName = '';

    public string $smtpFooter = '';

    public string $smtpTestTo = '';

    public string $smtpTestMessage = '';

    public bool $smtpTestOk = false;

    /** Emailed 6-digit code on a browser the console has not seen before. */
    public bool $emailLoginVerification = false;

    // ---- Apprise notifications -------------------------------------------

    public bool $appriseEnabled = false;

    /** Write-only saved transport fields; blank preserves encrypted values. */
    public string $appriseEndpoint = '';

    public string $appriseMode = 'config';

    public string $appriseConfigKey = '';

    public string $appriseUrls = '';

    public bool $appriseEndpointSet = false;

    public bool $appriseConfigKeySet = false;

    public bool $appriseUrlsSet = false;

    public bool $appriseHeadersSet = false;

    #[Locked]
    public bool $appriseHeadersPending = false;

    #[Locked]
    public string $appriseVersion;

    public int $appriseCooldownMinutes = 15;

    /** Extra minutes a device must remain offline before an alert is sent. */
    public int $appriseOfflineGraceMinutes = 0;

    /** Device or group selected for a bounded presence-alert maintenance window. */
    public string $presenceSnoozeTargetType = DevicePresenceSnooze::TARGET_DEVICE;

    public int $presenceSnoozeTargetId = 0;

    public int $presenceSnoozeMinutes = 60;

    /** @var array<string, bool> */
    public array $appriseEvents = [];

    /** @var array<string, string> */
    public array $appriseScopes = [];

    /** @var array<string, array<int, int|string>> */
    public array $appriseScopeGroups = [];

    /** @var array<string, array<int, int|string>> */
    public array $appriseScopeDevices = [];

    public string $appriseTestMessage = '';

    public bool $appriseTestOk = false;

    public int $emailTrustedDeviceDays = 30;

    // Monitoring and the CortenDesk Agent (docs/monitoring).
    public bool $monitoringEnabled = false;

    public int $monitoringInterval = Monitoring::DEFAULT_INTERVAL;

    public int $monitoringRetentionDays = Monitoring::DEFAULT_RETENTION;

    public bool $monitoringCommands = false;

    /** Agent connection URL; empty uses this console's address. */
    public string $monitoringAgentUrl = '';

    public bool $monitoringAutoUpdate = true;

    public bool $saved = false;

    public string $pruneResult = '';

    public function mount(): void
    {
        // "View" opens the screen read-only; every mutator below re-checks for
        // "Manage" (PLAN D4). Nothing loaded here is a decrypted secret — only
        // *Set booleans — so a view-only role cannot read the SSO or SMTP
        // credentials out of the component state. Keep it that way: any future
        // card that hydrates a plaintext secret into a public property would
        // leak it to a view-only role.
        $this->authorizeConsole('setting', 'r');

        $this->idServer = Setting::server('id_server');
        $this->relayServer = Setting::server('relay_server');
        $this->monitoringEnabled = Monitoring::enabled();
        $this->monitoringInterval = Monitoring::interval();
        $this->monitoringRetentionDays = Monitoring::retentionDays();
        $this->monitoringCommands = Monitoring::commandsEnabled();
        $this->monitoringAgentUrl = Monitoring::agentUrl();
        $this->monitoringAutoUpdate = Monitoring::autoUpdate();
        $this->publicKey = Setting::server('public_key');
        $this->onlineWindow = (int) (Setting::get('online_window', (string) config('cortendesk.online_window')) ?: 60);
        $this->rdgenUrl = Setting::get('rdgen_url', config('cortendesk.rdgen_url')) ?? '';
        $this->clientUrlScheme = ClientLink::scheme();
        $this->downloadsOnLogin = Setting::get('downloads_on_login', config('cortendesk.downloads_on_login') ? '1' : '0') === '1';
        $this->logRetentionDays = (int) (Setting::get('log_retention_days', (string) config('cortendesk.log_retention_days')) ?: 0);
        $this->requireDeviceApproval = (bool) Setting::get('require_device_approval', '0');
        $this->autoApproveSignedIn = DeviceEnrollment::autoApproveSignedIn();
        $this->newDevicesIncomingOnly = DeviceEnrollment::newDevicesIncomingOnly();
        $this->webClientWebRtc = Setting::get(IceServers::SETTING_WEB_CLIENT, '1') === '1';
        $this->webClientIceServers = (string) Setting::get(IceServers::SETTING_WEB_CLIENT_SERVERS, '');
        $this->defaultDeviceGroupId = DeviceEnrollment::defaultGroup()?->id ?? 0;
        $this->serverAccessMode = ServerLink::mode();
        $this->serverIpMatch = ServerLink::ipMatch();
        $this->twoFactorRequired = Setting::get('two_factor_required', '0') === '1';
        $this->twoFactorRequiredAdmins = Setting::get('two_factor_required_admins', '0') === '1';

        $this->oidcEnabled = Setting::get('oidc_enabled', '0') === '1';
        $this->oidcDiscoveryUrl = Setting::get('oidc_discovery_url', '') ?? '';
        $this->oidcPublicBaseUrl = Setting::get('oidc_public_base_url', '') ?? '';
        $this->oidcClientId = Setting::get('oidc_client_id', '') ?? '';
        $this->oidcClientSecretSet = trim((string) Setting::get('oidc_client_secret', '')) !== '';
        $this->oidcScopes = Setting::get('oidc_scopes', 'openid email profile') ?? '';
        $this->oidcButtonLabel = Setting::get('oidc_button_label', '') ?? '';
        $this->oidcNewUserPolicy = Setting::get('oidc_new_user_policy', 'deny') ?? 'deny';
        $this->oidcDefaultAdmin = Setting::get('oidc_default_admin', '0') === '1';
        $this->oidcDefaultGroupId = (int) (Setting::get('oidc_default_group_id', '0') ?: 0);
        $this->oidcAllowedDomains = Setting::get('oidc_allowed_domains', '') ?? '';
        $this->oidcRequireVerifiedEmail = Setting::get('oidc_require_verified_email', '0') === '1';
        $this->oidcLogoutEnabled = Setting::get('oidc_logout_enabled', '0') === '1';
        $this->oidcDisableLocalLogin = Setting::get('oidc_disable_local_login', '0') === '1';

        $this->smtpEnabled = Setting::get('smtp_enabled', '0') === '1';
        $this->smtpHost = Setting::get('smtp_host', '') ?? '';
        $this->smtpPort = (int) (Setting::get('smtp_port', '587') ?: 587);
        $this->smtpEncryption = Setting::get('smtp_encryption', 'starttls') ?? 'starttls';
        $this->smtpUsername = Setting::get('smtp_username', '') ?? '';
        $this->smtpSkipCertCheck = Setting::get('smtp_skip_cert_check', '0') === '1';
        $this->smtpPasswordSet = trim((string) Setting::get('smtp_password', '')) !== '';
        $this->smtpFromAddress = Setting::get('smtp_from_address', '') ?? '';
        $this->smtpFromName = Setting::get('smtp_from_name', '') ?? '';
        $this->smtpFooter = Setting::get('smtp_footer', '') ?? '';
        $this->smtpTestTo = (string) (auth()->user()?->email ?: '');
        $this->emailLoginVerification = Setting::get('email_login_verification', '0') === '1';
        $this->emailTrustedDeviceDays = (int) (Setting::get('email_trusted_device_days', '30') ?: 30);

        $this->appriseEnabled = Setting::get('apprise_enabled', '0') === '1';
        $this->loadAppriseTransport();
        $this->appriseCooldownMinutes = (int) (Setting::get('apprise_cooldown_minutes', '15') ?: 15);
        $this->appriseOfflineGraceMinutes = (int) (Setting::get('apprise_offline_grace_minutes', '0') ?: 0);
        foreach (AppriseNotifications::EVENTS as $event => $_label) {
            $suffix = str_replace('.', '_', $event);
            $this->appriseEvents[$suffix] = Setting::get('apprise_event_'.$suffix, '0') === '1';
            $this->appriseScopes[$suffix] = Setting::get('apprise_scope_'.$suffix, 'all') === 'selected' ? 'selected' : 'all';
            $this->appriseScopeGroups[$suffix] = json_decode((string) Setting::get('apprise_scope_groups_'.$suffix, '[]'), true) ?: [];
            $this->appriseScopeDevices[$suffix] = json_decode((string) Setting::get('apprise_scope_devices_'.$suffix, '[]'), true) ?: [];
        }

        $this->loadRelayLimits();
        $this->relaysLive = AdvertisedRelays::available() ? app(AdvertisedRelays::class)->live() : null;

        $stored = json_decode(Setting::get('relay_servers', '') ?: '[]', true);
        $this->relayServers = is_array($stored) ? array_values(array_map(fn ($r) => [
            'address' => (string) ($r['address'] ?? ''),
            'geo' => (string) ($r['geo'] ?? ''),
        ], $stored)) : [];
    }

    private function loadRelayLimits(): void
    {
        if (! RelayLimits::available()) {
            return;
        }
        $limits = app(RelayLimits::class);
        $saved = $limits->saved();
        $this->relayLive = $limits->live();
        $this->relayLimits = $saved ?? $this->relayLive ?? RelayLimits::DEFAULTS;
        $this->relayLimitsDrift = $saved !== null && $this->relayLive !== null && $saved != $this->relayLive;
    }

    public function saveRelayLimits(): void
    {
        $this->authorizeConsole('setting', 'rw');
        if (! RelayLimits::available()) {
            return;
        }

        $this->tab = 'server';
        $this->validate(collect(RelayLimits::RULES)->mapWithKeys(fn ($rule, $field) => ['relayLimits.'.$field => $rule])->all());

        $applied = app(RelayLimits::class)->save($this->relayLimits);
        $l = RelayLimits::normalize($this->relayLimits);
        ConsoleAudit::record('settings.relay-limits', sprintf(
            'Relay limits set to %d Mb/s per session, %d Mb/s total, %s',
            $l['single'], $l['total'],
            $l['slowDown'] ? sprintf('%d Mb/s after %d min above %d%%', $l['slowTo'], $l['slowAfter'], $l['slowAbove']) : 'no slowdown',
        ), 'settings', null);

        $this->loadRelayLimits();
        $this->relayLimitsResult = $applied ? 'applied' : 'pending';
    }

    /** Fill the form with hbbr's built-in values; nothing changes until Save. */
    public function resetRelayLimits(): void
    {
        $this->authorizeConsole('setting', 'rw');

        $this->relayLimits = RelayLimits::DEFAULTS;
        $this->resetValidation();
    }

    /** Append a blank relay row for the operator to fill in. */
    public function addRelay(): void
    {
        $this->authorizeConsole('setting', 'rw');

        $this->relayServers[] = ['address' => '', 'geo' => ''];
    }

    /** Drop a relay row and re-index the list. */
    public function removeRelay(int $index): void
    {
        $this->authorizeConsole('setting', 'rw');

        unset($this->relayServers[$index]);
        $this->relayServers = array_values($this->relayServers);
    }

    /**
     * Which tab renders a validated field. One validate() spans every tab, so
     * a failure can belong to a pane the operator is not looking at — save()
     * jumps there, or the only visible symptom is a Save button that does
     * nothing (#18's reporter met this shape on the security tab).
     */
    private static function tabForField(string $field): ?string
    {
        $root = strtok($field, '.');

        return match (true) {
            str_starts_with($root, 'oidc') => 'sso',
            str_starts_with($root, 'smtp') => 'email',
            str_starts_with($root, 'apprise') => 'notifications',
            str_starts_with($root, 'monitoring') => 'monitoring',
            $root === 'logRetentionDays' => 'maintenance',
            in_array($root, ['twoFactorRequired', 'twoFactorRequiredAdmins', 'emailLoginVerification', 'emailTrustedDeviceDays'], true) => 'security',
            in_array($root, ['idServer', 'relayServer', 'publicKey', 'onlineWindow', 'rdgenUrl', 'clientUrlScheme', 'downloadsOnLogin', 'relayServers', 'requireDeviceApproval', 'autoApproveSignedIn', 'newDevicesIncomingOnly', 'defaultDeviceGroupId', 'serverAccessMode', 'serverIpMatch', 'webClientWebRtc', 'webClientIceServers'], true) => 'server',
            default => null,
        };
    }

    /** Header values are write-only action inputs, never public component state. */
    public function save(#[\SensitiveParameter] array $headerRows = [], bool $clearHeaders = false): bool
    {
        $this->authorizeConsole('setting', 'rw');
        $this->saved = false;

        // The same normalized blanks mean "keep" for validation, binding and storage.
        $this->appriseEndpoint = trim($this->appriseEndpoint);
        $this->appriseConfigKey = trim($this->appriseConfigKey);
        $this->appriseUrls = trim($this->appriseUrls);

        // The editor clears its transient inputs on submit. Remember only that
        // an edit needs retrying, including across early returns on other tabs.
        $editingHeaders = $clearHeaders || array_filter($headerRows, fn ($row) => $row !== ['', '']) !== [];
        if ($editingHeaders) {
            $this->appriseHeadersPending = true;
        }

        try {
            $this->validate([
                'idServer' => 'nullable|string|max:255',
                'relayServer' => 'nullable|string|max:255',
                'publicKey' => 'nullable|string|max:255',
                'onlineWindow' => 'required|integer|min:20|max:600',
                'rdgenUrl' => 'nullable|url|max:255',
                'clientUrlScheme' => 'nullable|string|max:64',
                'logRetentionDays' => 'required|integer|min:0|max:3650',
                'defaultDeviceGroupId' => 'required|integer|min:0',
                'serverAccessMode' => 'required|in:'.ServerLink::MODE_OPEN.','.ServerLink::MODE_APPROVED,
                'relayServers' => 'array',
                'relayServers.*.address' => 'nullable|string|max:255',
                'relayServers.*.geo' => 'nullable|string|max:64',
                'oidcDiscoveryUrl' => 'nullable|url|max:255',
                'oidcPublicBaseUrl' => 'nullable|url|max:255',
                'oidcClientId' => 'nullable|string|max:255',
                'oidcClientSecret' => 'nullable|string|max:512',
                'oidcScopes' => 'nullable|string|max:255',
                'oidcButtonLabel' => 'nullable|string|max:64',
                'oidcNewUserPolicy' => 'required|in:deny,pending,active',
                'oidcDefaultGroupId' => 'nullable|integer|min:0',
                'oidcAllowedDomains' => 'nullable|string|max:512',
                'smtpHost' => 'nullable|string|max:255',
                'smtpPort' => 'required|integer|min:1|max:65535',
                'smtpEncryption' => 'required|in:starttls,ssl,none',
                'smtpUsername' => 'nullable|string|max:255',
                'smtpPassword' => 'nullable|string|max:512',
                'smtpFromAddress' => 'nullable|email|max:255',
                'smtpFromName' => 'nullable|string|max:64',
                'smtpFooter' => 'nullable|string|max:500',
                'emailTrustedDeviceDays' => 'required|integer|min:1|max:365',
                'appriseEndpoint' => 'nullable|url:http,https|max:2048',
                'appriseMode' => 'required|in:config,urls',
                'appriseConfigKey' => 'nullable|string|max:255',
                'appriseUrls' => 'nullable|string|max:10000',
                'appriseCooldownMinutes' => 'required|integer|min:0|max:1440',
                'appriseOfflineGraceMinutes' => 'required|integer|min:0|max:1440',
                'monitoringInterval' => 'required|integer|min:'.Monitoring::MIN_INTERVAL.'|max:'.Monitoring::MAX_INTERVAL,
                'monitoringRetentionDays' => 'required|integer|min:1|max:'.Monitoring::MAX_RETENTION,
                'monitoringAgentUrl' => ['nullable', 'url:http,https', 'max:255', function ($attribute, $value, $fail) {
                    if ($value !== '' && ! Monitoring::agentUrlWorks($value)) {
                        $fail(__('monitoring.agent_url_needs_https'));
                    }
                    if (preg_match('/[?#\s\'"`$]/', (string) $value)) {
                        $fail(__('monitoring.agent_url_plain'));
                    }
                }],
            ]);
            if ($this->appriseHeadersPending && ! $editingHeaders) {
                throw ValidationException::withMessages(['appriseHeadersSet' => __('settings.apprise_headers_retry')]);
            }
        } catch (ValidationException $e) {
            $this->tab = self::tabForField((string) array_key_first($e->errors())) ?? $this->tab;

            throw $e;
        }

        if (IceServers::normalize($this->webClientIceServers) === null) {
            $this->tab = 'server';
            $bad = IceServers::firstInvalid($this->webClientIceServers);
            $this->addError('webClientIceServers', $bad === null
                ? __('messages.ice_servers_too_many', ['max' => IceServers::MAX_ENTRIES])
                : __('messages.ice_server_invalid', ['entry' => $bad]));

            return false;
        }

        if (trim($this->clientUrlScheme) !== '' && ClientLink::normalize($this->clientUrlScheme) === '') {
            $this->tab = 'server';
            $this->addError('clientUrlScheme', __('messages.url_scheme_rule'));

            return false;
        }

        if ($this->defaultDeviceGroupId > 0 && ! DeviceGroup::query()->whereKey($this->defaultDeviceGroupId)->exists()) {
            $this->tab = 'server';
            $this->addError('defaultDeviceGroupId', __('messages.group_gone'));

            return false;
        }

        // Turning SSO on without the three fields needed to reach a provider
        // would hide the password form behind a door that doesn't open.
        if ($this->oidcEnabled) {
            $missingSecret = $this->oidcClientSecret === '' && ! $this->oidcClientSecretSet;

            if ($this->oidcDiscoveryUrl === '' || $this->oidcClientId === '' || $missingSecret) {
                $this->tab = 'sso';
                $this->addError('oidcDiscoveryUrl', __('messages.sso_fields_required'));

                return false;
            }
        }

        // Switching email on without somewhere to send from would silently
        // swallow every invitation and sign-in code.
        if ($this->smtpEnabled && (trim($this->smtpHost) === '' || trim($this->smtpFromAddress) === '')) {
            $this->tab = 'email';
            $this->addError('smtpHost', __('messages.smtp_fields_required'));

            return false;
        }

        // Validate and persist the transport as a unit before writing unrelated settings.
        try {
            DB::transaction(fn () => $this->saveApprise($headerRows, $clearHeaders));
        } catch (ValidationException $e) {
            $this->tab = 'notifications';

            throw $e;
        }

        // Drop blank rows; persist the pool as JSON in the Setting model. The single
        // relay_server value stays as the fallback for empty lists (docs/relay-protocol.md).
        $relays = array_values(array_filter(array_map(fn ($r) => [
            'address' => trim((string) ($r['address'] ?? '')),
            'geo' => trim((string) ($r['geo'] ?? '')),
        ], $this->relayServers), fn ($r) => $r['address'] !== ''));

        $this->relayServers = $relays;
        Setting::put('relay_servers', json_encode($relays));

        Setting::put('id_server', trim($this->idServer));
        // The field shows the environment's address until one is saved. Left
        // as it was, it stays unsaved: the bundled ID server hands a saved
        // address to clients (#181), and a copy of the environment's would go
        // stale the day CORTENDESK_RELAY_SERVER or APP_URL changes.
        $relayServer = trim($this->relayServer);
        Setting::put('relay_server', $relayServer === trim((string) config('cortendesk.relay_server')) ? '' : $relayServer);
        if (AdvertisedRelays::available()) {
            $relayService = app(AdvertisedRelays::class);
            // hbbs swaps the list a moment after the command, so show what was sent.
            $this->relaysLive = $relayService->apply() ? $relayService->addresses() : $relayService->live();
        }
        // Pasting a key through an editor commonly drags in a trailing newline
        // or space. The comparison is exact, so an untrimmed key fails exactly
        // like a wrong one and there is nothing on screen to hint at why.
        if (Setting::bundledServerKey() === '') {
            Setting::put('public_key', trim($this->publicKey));
        }
        Setting::put('online_window', (string) $this->onlineWindow);
        Setting::put('rdgen_url', rtrim($this->rdgenUrl, '/'));
        $this->clientUrlScheme = ClientLink::normalize($this->clientUrlScheme) ?: ClientLink::DEFAULT;
        Setting::put(ClientLink::SETTING, $this->clientUrlScheme);
        Setting::put('downloads_on_login', $this->downloadsOnLogin ? '1' : '0');
        Setting::put('log_retention_days', (string) $this->logRetentionDays);
        Setting::put('require_device_approval', $this->requireDeviceApproval ? '1' : '0');
        Setting::put(DeviceEnrollment::SETTING_AUTO_APPROVE, $this->autoApproveSignedIn ? '1' : '0');
        Setting::put(DeviceEnrollment::SETTING_NEW_INCOMING_ONLY, $this->newDevicesIncomingOnly ? '1' : '0');
        Setting::put(IceServers::SETTING_WEB_CLIENT, $this->webClientWebRtc ? '1' : '0');
        $this->webClientIceServers = (string) IceServers::normalize($this->webClientIceServers);
        Setting::put(IceServers::SETTING_WEB_CLIENT_SERVERS, $this->webClientIceServers);
        Setting::put(DeviceEnrollment::SETTING_DEFAULT_GROUP, (string) $this->defaultDeviceGroupId);
        if ($this->serverAccessMode !== ServerLink::mode()) {
            Setting::put('server_access_mode', $this->serverAccessMode);
            ConsoleAudit::record('settings.server-access', 'Server access set to '.$this->serverAccessMode, 'settings', null);
        }
        if ($this->serverIpMatch !== ServerLink::ipMatch()) {
            Setting::put('server_ip_match', $this->serverIpMatch ? '1' : '0');
            ConsoleAudit::record('settings.server-ip-match', 'Signed-out devices '.($this->serverIpMatch ? 'identified' : 'not identified').' by IP address', 'settings', null);
        }
        if ($this->monitoringEnabled !== Monitoring::enabled()) {
            Setting::put(Monitoring::SETTING_ENABLED, $this->monitoringEnabled ? '1' : '0');
            ConsoleAudit::record('settings.monitoring', 'Monitoring '.($this->monitoringEnabled ? 'enabled' : 'disabled'), 'settings', null);
        }
        if ($this->monitoringCommands !== Monitoring::commandsEnabled()) {
            Setting::put(Monitoring::SETTING_COMMANDS, $this->monitoringCommands ? '1' : '0');
            ConsoleAudit::record('settings.monitoring-commands', 'Remote commands '.($this->monitoringCommands ? 'allowed' : 'turned off'), 'settings', null);
        }
        $agentUrl = rtrim(trim($this->monitoringAgentUrl), '/');
        if ($agentUrl !== Monitoring::agentUrl()) {
            Setting::put(Monitoring::SETTING_AGENT_URL, $agentUrl);
            ConsoleAudit::record('settings.monitoring-agent-url', 'Agent connection URL set to '.($agentUrl ?: 'this console'), 'settings', null);
        }
        $this->monitoringAgentUrl = $agentUrl;
        if ($this->monitoringAutoUpdate !== Monitoring::autoUpdate()) {
            Setting::put(Monitoring::SETTING_AUTO_UPDATE, $this->monitoringAutoUpdate ? '1' : '0');
            ConsoleAudit::record('settings.monitoring-auto-update', 'Automatic agent updates '.($this->monitoringAutoUpdate ? 'on' : 'off'), 'settings', null);
        }
        Setting::put(Monitoring::SETTING_INTERVAL, (string) $this->monitoringInterval);
        Setting::put(Monitoring::SETTING_RETENTION, (string) $this->monitoringRetentionDays);
        Setting::put('two_factor_required', $this->twoFactorRequired ? '1' : '0');
        Setting::put('two_factor_required_admins', $this->twoFactorRequiredAdmins ? '1' : '0');

        Setting::put('oidc_enabled', $this->oidcEnabled ? '1' : '0');
        Setting::put('oidc_discovery_url', rtrim(trim($this->oidcDiscoveryUrl), '/'));
        Setting::put('oidc_public_base_url', rtrim(trim($this->oidcPublicBaseUrl), '/'));
        Setting::put('oidc_client_id', trim($this->oidcClientId));
        Setting::put('oidc_scopes', trim($this->oidcScopes));
        Setting::put('oidc_button_label', trim($this->oidcButtonLabel));
        Setting::put('oidc_new_user_policy', $this->oidcNewUserPolicy);
        Setting::put('oidc_default_admin', $this->oidcDefaultAdmin ? '1' : '0');
        Setting::put('oidc_default_group_id', (string) $this->oidcDefaultGroupId);
        Setting::put('oidc_allowed_domains', trim($this->oidcAllowedDomains));
        Setting::put('oidc_require_verified_email', $this->oidcRequireVerifiedEmail ? '1' : '0');
        Setting::put('oidc_logout_enabled', $this->oidcLogoutEnabled ? '1' : '0');
        Setting::put('oidc_disable_local_login', $this->oidcDisableLocalLogin ? '1' : '0');

        // Blank means "leave the stored secret alone" — the field is never
        // populated with the real value, so a save from the UI must not wipe it.
        if ($this->oidcClientSecret !== '') {
            Setting::put('oidc_client_secret', Crypt::encryptString($this->oidcClientSecret));
            $this->oidcClientSecret = '';
            $this->oidcClientSecretSet = true;
        }

        Setting::put('smtp_enabled', $this->smtpEnabled ? '1' : '0');
        Setting::put('smtp_host', trim($this->smtpHost));
        Setting::put('smtp_port', (string) $this->smtpPort);
        Setting::put('smtp_encryption', $this->smtpEncryption);
        Setting::put('smtp_username', trim($this->smtpUsername));
        Setting::put('smtp_skip_cert_check', $this->smtpSkipCertCheck ? '1' : '0');
        Setting::put('smtp_from_address', trim($this->smtpFromAddress));
        Setting::put('smtp_from_name', trim($this->smtpFromName));
        Setting::put('smtp_footer', trim($this->smtpFooter));
        Setting::put('email_trusted_device_days', (string) $this->emailTrustedDeviceDays);

        // Blank means "leave the stored password alone" — same rule as the SSO
        // client secret above.
        if ($this->smtpPassword !== '') {
            Setting::put('smtp_password', Crypt::encryptString($this->smtpPassword));
            $this->smtpPassword = '';
            $this->smtpPasswordSet = true;
        }

        // Emailed sign-in codes can only be armed once email actually works —
        // otherwise the switch would demand a code nobody can ever receive.
        $canVerifyByEmail = app(MailSettings::class)->isEnabled();
        $this->emailLoginVerification = $this->emailLoginVerification && $canVerifyByEmail;
        Setting::put('email_login_verification', $this->emailLoginVerification ? '1' : '0');

        // Endpoints and keys may have moved with the provider URL.
        app(OidcService::class)->forgetCaches();

        ConsoleAudit::record('settings.update', 'Updated server settings', 'settings', null);

        $this->appriseHeadersPending = false;
        $this->saved = true;

        // Acknowledge this particular action, not the banner from a previous save.
        return true;
    }

    private function loadAppriseTransport(): void
    {
        $transport = AppriseNotifications::transport();
        $this->appriseVersion = self::transportVersion($transport);
        $this->appriseMode = $transport['apprise_delivery_mode'] === 'urls' ? 'urls' : 'config';
        $this->appriseEndpointSet = $transport['apprise_endpoint'] !== '';
        $this->appriseConfigKeySet = $transport['apprise_config_key'] !== '';
        $this->appriseUrlsSet = $transport['apprise_urls'] !== '';
        $this->appriseHeadersSet = $transport['apprise_headers'] !== '';
    }

    private static function transportVersion(array $transport): string
    {
        return hash('sha256', serialize($transport));
    }

    private function saveApprise(#[\SensitiveParameter] array $headerRows, bool $clearHeaders): void
    {
        // Take an exclusive lock even on first setup (there may be no rows yet).
        // On duplicate key the upsert leaves the existing delivery mode intact.
        DB::table('settings')->upsert(
            ['key' => 'apprise_delivery_mode', 'value' => AppriseNotifications::MODE_CONFIG], ['key'], ['key'],
        );
        $transport = AppriseNotifications::transport(lock: true);
        if ($this->appriseVersion !== self::transportVersion($transport)) {
            throw ValidationException::withMessages(['appriseHeadersSet' => __('messages.restore_reload')]);
        }

        $encryptedHeaders = app(AppriseNotifications::class)->prepareHeaders(
            $headerRows, $clearHeaders, $this->appriseEndpoint, $this->appriseMode, $this->appriseConfigKey, $transport,
        );

        if ($encryptedHeaders !== null) {
            Setting::put('apprise_headers', $encryptedHeaders);
        }
        Setting::put('apprise_enabled', $this->appriseEnabled ? '1' : '0');
        Setting::put('apprise_delivery_mode', $this->appriseMode);
        Setting::put('apprise_cooldown_minutes', (string) $this->appriseCooldownMinutes);
        Setting::put('apprise_offline_grace_minutes', (string) $this->appriseOfflineGraceMinutes);
        foreach (AppriseNotifications::EVENTS as $event => $_label) {
            $suffix = str_replace('.', '_', $event);
            Setting::put('apprise_event_'.$suffix, ! empty($this->appriseEvents[$suffix]) ? '1' : '0');
            $scope = ($this->appriseScopes[$suffix] ?? 'all') === 'selected' ? 'selected' : 'all';
            Setting::put('apprise_scope_'.$suffix, $scope);
            Setting::put('apprise_scope_groups_'.$suffix, json_encode(array_values(array_unique(array_map('intval', $this->appriseScopeGroups[$suffix] ?? [])))));
            Setting::put('apprise_scope_devices_'.$suffix, json_encode(array_values(array_unique(array_map('intval', $this->appriseScopeDevices[$suffix] ?? [])))));
        }
        if ($this->appriseEndpoint !== '') {
            Setting::put('apprise_endpoint', Crypt::encryptString($this->appriseEndpoint));
            $this->appriseEndpoint = '';
        }
        if ($this->appriseConfigKey !== '') {
            Setting::put('apprise_config_key', Crypt::encryptString($this->appriseConfigKey));
            $this->appriseConfigKey = '';
        }
        if ($this->appriseUrls !== '') {
            $urls = preg_split('/[\r\n]+/', $this->appriseUrls) ?: [];
            Setting::put('apprise_urls', Crypt::encryptString(json_encode(array_values(array_filter(array_map('trim', $urls))))));
            $this->appriseUrls = '';
        }
        $this->loadAppriseTransport();
    }

    /** "Prune now": run retention immediately and surface the summary line. */
    public function pruneNow(): void
    {
        $this->authorizeConsole('setting', 'rw');

        Setting::put('log_retention_days', (string) $this->logRetentionDays);
        Artisan::call('cortendesk:prune-logs');
        $this->pruneResult = trim(Artisan::output());

        ConsoleAudit::record('logs.prune', 'Pruned logs older than '.$this->logRetentionDays.' days', 'logs', null);
    }

    /**
     * Probe the configured provider without saving, so an operator can prove
     * the URL and network path work before switching SSO on.
     */
    public function testOidc(): void
    {
        $this->authorizeConsole('setting', 'rw');

        $service = app(OidcService::class);

        if (! $service->isConfigured()) {
            $this->oidcTestOk = false;
            $this->oidcTestMessage = __('messages.sso_save_first');

            return;
        }

        $result = $service->test();
        $this->oidcTestOk = $result['ok'];
        $this->oidcTestMessage = $result['message'];
    }

    /**
     * Deliver a real message through the SAVED settings, so an operator sees
     * the relay's own error rather than a generic failure. Unsaved form state
     * is deliberately not used — same contract as Test Connection for SSO.
     */
    public function sendTestEmail(): void
    {
        $this->authorizeConsole('setting', 'rw');

        $mail = app(MailSettings::class);

        if (! $mail->isConfigured()) {
            $this->smtpTestOk = false;
            $this->smtpTestMessage = __('messages.smtp_save_first');

            return;
        }

        $to = trim($this->smtpTestTo);

        if ($to === '' || ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->smtpTestOk = false;
            $this->smtpTestMessage = __('messages.test_address_invalid');

            return;
        }

        $result = $mail->test($to);
        $this->smtpTestOk = $result['ok'];
        $this->smtpTestMessage = $result['message'];

        ConsoleAudit::record('settings.mail-test', 'Sent a test email to '.$to, 'settings', null);
    }

    public function createPresenceSnooze(): void
    {
        $this->authorizePresenceMaintenance();
        $this->validate([
            'presenceSnoozeTargetType' => 'required|in:device,group',
            'presenceSnoozeTargetId' => 'required|integer|min:1',
            'presenceSnoozeMinutes' => 'required|integer|min:15|max:10080',
        ]);

        $expiresAt = now()->addMinutes($this->presenceSnoozeMinutes);
        if ($this->presenceSnoozeTargetType === DevicePresenceSnooze::TARGET_DEVICE) {
            $target = Device::query()->approved()->findOrFail($this->presenceSnoozeTargetId);
            DevicePresenceSnooze::snoozeDevice($target, $expiresAt);
        } else {
            $target = DeviceGroup::query()->findOrFail($this->presenceSnoozeTargetId);
            DevicePresenceSnooze::snoozeGroup($target, $expiresAt);
        }

        ConsoleAudit::record('settings.presence-snooze', 'Snoozed device presence alerts until '.$expiresAt->toDateTimeString(), 'settings', null);
        $this->presenceSnoozeTargetId = 0;
    }

    public function clearPresenceSnooze(int $id): void
    {
        $this->authorizePresenceMaintenance();
        DevicePresenceSnooze::query()->whereKey($id)->delete();
        ConsoleAudit::record('settings.presence-snooze-clear', 'Cleared a device presence alert snooze', 'settings', null);
    }

    public function sendTestNotification(): void
    {
        $this->authorizeConsole('setting', 'rw');
        $delivery = app(AppriseNotifications::class)->test();
        $this->appriseTestOk = $delivery->status === NotificationDelivery::STATUS_SENT;
        $this->appriseTestMessage = $this->appriseTestOk
            ? __('messages.test_notification_sent')
            : ($delivery->error ?: __('messages.notification_failed'));
        ConsoleAudit::record('settings.notification-test', 'Sent an Apprise test notification', 'settings', null);
    }

    private function authorizePresenceMaintenance(): void
    {
        abort_unless(auth()->user()?->is_admin, 403);
    }

    /**
     * The device behind each listed delivery, keyed by delivery id, so the
     * row can name and link it (issue #53). The subject carries a RustDesk
     * id for device events and an alarm id for security alarms; logins have
     * no device. Deleted devices simply do not resolve.
     *
     * @param  Collection<int, NotificationDelivery>  $deliveries
     * @return Collection<int, Device>
     */
    private function deliveryDevices($deliveries)
    {
        $rustdeskIdFor = [];
        $alarmIds = [];
        foreach ($deliveries as $delivery) {
            $subject = (string) $delivery->subject;
            if (str_starts_with($subject, 'device:')) {
                $rustdeskIdFor[$delivery->id] = substr($subject, 7);
            } elseif (str_starts_with($subject, 'alarm:')) {
                $alarmIds[$delivery->id] = (int) substr($subject, 6);
            }
        }
        if ($alarmIds !== []) {
            $alarmDevice = AlarmLog::query()->whereIn('id', $alarmIds)->pluck('rustdesk_id', 'id');
            foreach ($alarmIds as $deliveryId => $alarmId) {
                if (isset($alarmDevice[$alarmId])) {
                    $rustdeskIdFor[$deliveryId] = $alarmDevice[$alarmId];
                }
            }
        }
        if ($rustdeskIdFor === []) {
            return collect();
        }
        $devices = Device::query()
            ->whereIn('rustdesk_id', array_unique($rustdeskIdFor))
            ->get(['id', 'rustdesk_id', 'alias', 'hostname'])
            ->keyBy('rustdesk_id');

        return collect($rustdeskIdFor)
            ->map(fn (string $rustdeskId) => $devices[$rustdeskId] ?? null)
            ->filter();
    }

    /**
     * Groups offered as the default for new devices: every group for an
     * administrator, otherwise only the ones the actor can see, plus the one
     * currently set so a save by a delegated manager cannot silently clear it.
     */
    private function selectableDefaultGroups(): Collection
    {
        $actor = auth()->user();
        $query = DeviceGroup::query()->orderBy('name');

        if (! $actor?->is_admin) {
            $visible = $actor?->accessibleDeviceGroupIds() ?? [];
            if ($this->defaultDeviceGroupId > 0) {
                $visible[] = $this->defaultDeviceGroupId;
            }
            $query->whereIn('id', $visible);
        }

        return $query->get(['id', 'name']);
    }

    /** Reset links are built on APP_URL, and one on this machine's own name reaches nobody. */
    private static function appUrlIsLocal(): bool
    {
        $host = trim((string) parse_url((string) config('app.url'), PHP_URL_HOST), '[]');

        return $host === '' || $host === 'localhost' || $host === '::1' || str_starts_with($host, '127.');
    }

    public function render()
    {
        $isAdmin = (bool) auth()->user()?->is_admin;

        if ($this->tab === 'backups' && ! $isAdmin) {
            $this->tab = 'server';
        }

        return view('livewire.settings-page', [
            'isAdmin' => $isAdmin,
            'appUrlIsLocal' => self::appUrlIsLocal(),
            'apiUrl' => rtrim(config('app.url'), '/'),
            'serverLink' => ServerLink::status(),
            'relayLimitsAvailable' => RelayLimits::available(),
            'bundledKey' => Setting::bundledServerKey() !== '',
            'userGroups' => UserGroup::query()->orderBy('name')->get(['id', 'name']),
            'oidcCallbackUrl' => route('login.oidc.callback'),
            // Sign-in from the RustDesk client returns here; the provider must
            // allow it as a redirect URI too (#124).
            'oidcClientCallbackUrl' => route('login.oidc.client-callback'),
            'mailEnabled' => app(MailSettings::class)->isEnabled(),
            'usersWithoutEmail' => LoginEmailVerification::usersWithoutEmail(),
            'appriseEventLabels' => collect(AppriseNotifications::EVENTS)->map(fn ($label, $event) => AppriseNotifications::eventLabel($event))->all(),
            'appriseDeviceGroups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'deviceGroups' => $this->selectableDefaultGroups(),
            'appriseDevices' => Device::query()->approved()->orderByRaw("COALESCE(NULLIF(alias, ''), NULLIF(hostname, ''), rustdesk_id)")->get(['id', 'rustdesk_id', 'alias', 'hostname']),
            'notificationDeliveries' => $deliveries = NotificationDelivery::query()->latest()->limit(10)->get(),
            'notificationDeliveryDevices' => $this->deliveryDevices($deliveries),
            'presenceSnoozes' => $isAdmin ? DevicePresenceSnooze::query()->active()->orderBy('expires_at')->get() : collect(),
            'presenceSnoozeGroups' => $isAdmin ? DeviceGroup::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'presenceSnoozeDevices' => $isAdmin ? Device::query()->approved()->orderByRaw("COALESCE(NULLIF(alias, ''), NULLIF(hostname, ''), rustdesk_id)")->get(['id', 'rustdesk_id', 'alias', 'hostname']) : collect(),
        ]);
    }
}
