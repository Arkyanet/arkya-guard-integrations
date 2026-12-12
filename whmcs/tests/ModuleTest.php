<?php

declare(strict_types=1);

namespace ArkyaGuard\Whmcs\Tests;

use Arkya\Guard\Client;
use ArkyaGuard\Whmcs\Module;
use ArkyaGuard\Whmcs\Store;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

final class ModuleTest extends TestCase
{
    private const KEY = 'agk_live_s3cr3tvalue';

    private const INSTALLATION = '0f1e2d3c-4b5a-4968-8776-655443322110';

    private const MARKER = ' · service #42 · 0f1e2d3c4b5a';

    private RoutedTransport $api;

    private array $factoryCalls = [];

    private int $clockMs = 1_800_000_000_000;

    private array $sleeps = [];

    protected function setUp(): void
    {
        $this->api = new RoutedTransport();
        $this->factoryCalls = [];
        $GLOBALS['moduleLog'] = [];
        $GLOBALS['CONFIG'] = ['Language' => 'french'];
        $_SESSION = [];
        $this->sleeps = [];
        Module::useClientFactory(function (string $key, string $baseUrl, callable $sleep): Client {
            $this->factoryCalls[] = [$key, $baseUrl];

            return new Client($key, $this->api, $baseUrl, $sleep);
        });
        Module::useClock(fn (): int => intdiv($this->clockMs, 1000));
        Module::useSleeper(function (int $milliseconds): void {
            $this->sleeps[] = $milliseconds;
            $this->clockMs += $milliseconds;
        });
        Store::forgetSchema();
        Capsule::reset([
            'mod_arkyaguard_settings' => [['name' => 'installation', 'value' => self::INSTALLATION]],
            'tblhosting' => [
                ['id' => 42, 'server' => 1, 'packageid' => 3, 'domainstatus' => 'Active', 'dedicatedip' => '', 'bwusage' => 0, 'bwlimit' => 0],
            ],
            'tblcustomfields' => [
                ['id' => 9, 'type' => 'product', 'relid' => 3, 'fieldname' => 'arkya_ip_id', 'adminonly' => 'on'],
            ],
            'tblcustomfieldsvalues' => [],
        ]);
    }

    protected function tearDown(): void
    {
        Module::useClientFactory(null);
        Module::useClock(null);
        Module::useSleeper(null);
        FakeConnection::$failure = null;
    }

    public function testMetaDataDeclaresAServerModule(): void
    {
        $meta = arkyaguard_MetaData();

        self::assertSame('1.1', $meta['APIVersion']);
        self::assertTrue($meta['RequiresServer']);
        self::assertNotEmpty($meta['DisplayName']);
    }

    public function testConfigOptionsListTheSixProductSettingsInOrder(): void
    {
        $options = arkyaguard_ConfigOptions();
        $types = array_column(array_values($options), 'Type');

        self::assertCount(6, $options);
        self::assertSame(['dropdown', 'text', 'dropdown', 'text', 'dropdown', 'dropdown'], $types);
        $values = array_values($options);
        self::assertSame(['BASIC', 'STANDARD', 'PRO'], array_keys($values[0]['Options']));
        self::assertSame(['generic', 'minecraft-java', 'fivem', 'novalife'], array_keys($values[2]['Options']));
        self::assertSame(['tcp', 'udp', 'both'], array_keys($values[4]['Options']));
        self::assertSame(['throttle', 'overage'], array_keys($values[5]['Options']));
    }

    public function testTestConnectionChecksTheKeyAgainstTheIpList(): void
    {
        $this->api->on('GET', 'ips', 200, []);

        self::assertSame(['success' => true, 'error' => ''], arkyaguard_TestConnection($this->params()));
        self::assertSame([[self::KEY, 'https://api.arkya.gg']], $this->factoryCalls);
    }

    public function testTestConnectionExplainsAnInvalidKey(): void
    {
        $this->api->on('GET', 'ips', 401, ['code' => 'guard.keyInvalid', 'message' => 'Invalid key ' . self::KEY]);

        $result = arkyaguard_TestConnection($this->params());

        self::assertFalse($result['success']);
        self::assertStringContainsString('Clé API inconnue, révoquée ou expirée', $result['error']);
        self::assertStringContainsString('guard.keyInvalid', $result['error']);
        self::assertStringNotContainsString(self::KEY, $result['error']);
    }

    public function testTestConnectionWithoutKeyNeedsNoCall(): void
    {
        $result = arkyaguard_TestConnection($this->params(['serverpassword' => '']));

        self::assertFalse($result['success']);
        self::assertStringContainsString('clé API', $result['error']);
        self::assertSame([], $this->api->requests);
    }

    public function testServerHostnameOverridesTheApiOverHttps(): void
    {
        $this->api->on('GET', 'ips', 200, []);

        arkyaguard_TestConnection($this->params(['serverhostname' => 'api.staging.example']));

        self::assertSame('https://api.staging.example', $this->factoryCalls[0][1]);
    }

    public function testCreateAccountOrdersTheIpAndStoresTheAddressAndId(): void
    {
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('POST', 'ips', 201, $this->ip());

        self::assertSame('success', arkyaguard_CreateAccount($this->params()));

        $order = $this->api->calls('POST', 'ips');
        self::assertCount(1, $order);
        self::assertSame([
            'formula' => 'PRO',
            'tunnelId' => 'tun_1',
            'name' => 'srv-42.example.net',
            'label' => 'Léa Martin' . self::MARKER,
            'overage' => 'throttle',
            'ports' => [['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'minecraft-java']],
        ], json_decode($order[0]['body'], true));
        self::assertSame('177.177.255.176', $this->hosting()['dedicatedip']);
        self::assertSame('hip_1', $this->storedId());
    }

    public function testCreateAccountUsesTheServiceNumberWithoutDomainAndTheCompanyAsLabel(): void
    {
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('POST', 'ips', 201, $this->ip());

        arkyaguard_CreateAccount($this->params([
            'domain' => '',
            'clientsdetails' => ['companyname' => 'Hébergeur Exemple SAS'],
        ]));

        $body = json_decode($this->api->calls('POST', 'ips')[0]['body'], true);
        self::assertSame('service-42', $body['name']);
        self::assertSame('Hébergeur Exemple SAS' . self::MARKER, $body['label']);
    }

    public function testCreateAccountCreatesTheHiddenFieldWhenTheProductHasNone(): void
    {
        Capsule::reset(['tblhosting' => Capsule::$tables['tblhosting']]);
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('POST', 'ips', 201, $this->ip());

        self::assertSame('success', arkyaguard_CreateAccount($this->params()));

        $field = Capsule::$tables['tblcustomfields'][0];
        self::assertSame('product', $field['type']);
        self::assertSame(3, $field['relid']);
        self::assertSame('arkya_ip_id', $field['fieldname']);
        self::assertSame('on', $field['adminonly']);
        self::assertSame('hip_1', $this->storedId());
    }

    public function testCreateAccountReplayedWithALiveIpOrdersNothing(): void
    {
        $this->api->on('GET', 'ips/hip_1', 200, $this->ip());

        self::assertSame('success', arkyaguard_CreateAccount($this->params(['link' => 'hip_1'])));

        self::assertSame([], $this->api->calls('POST', 'ips'));
        self::assertSame('177.177.255.176', $this->hosting()['dedicatedip']);
    }

    public function testCreateAccountRecoversAnIpOrderedBeforeAFailedSave(): void
    {
        $this->api->on('GET', 'ips', 200, [
            $this->ip(['id' => 'hip_other', 'ip' => '177.177.255.180', 'label' => 'Autre · service #4 · 0f1e2d3c4b5a']),
            $this->ip(['id' => 'hip_9', 'ip' => '177.177.255.181', 'status' => 'DELETED']),
            $this->ip(['id' => 'hip_1']),
        ]);

        self::assertSame('success', arkyaguard_CreateAccount($this->params()));

        self::assertSame([], $this->api->calls('POST', 'ips'));
        self::assertSame('hip_1', $this->storedId());
    }

    public function testCreateAccountOrdersAgainWhenTheStoredIpWasReleased(): void
    {
        $this->api->on('GET', 'ips/hip_old', 404, ['code' => 'guard.hostedNotFound', 'message' => 'Not found']);
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('POST', 'ips', 201, $this->ip(['id' => 'hip_2', 'ip' => '177.177.255.177']));

        self::assertSame('success', arkyaguard_CreateAccount($this->params(['link' => 'hip_old'])));

        self::assertSame('hip_2', $this->storedId());
        self::assertSame('177.177.255.177', $this->hosting()['dedicatedip']);
    }

    public function testHostingLimitGivesAReadableMessage(): void
    {
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('POST', 'ips', 409, ['code' => 'guard.hostingLimit', 'message' => 'IP limit reached']);

        $result = arkyaguard_CreateAccount($this->params());

        self::assertStringContainsString('plafond d\'IP', $result);
        self::assertStringContainsString('(guard.hostingLimit)', $result);
        self::assertSame('', $this->hosting()['dedicatedip']);
        self::assertEmpty($this->storedId());
    }

    public function testUnknownCodeFallsBackToAGenericMessageWithTheCode(): void
    {
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('POST', 'ips', 422, ['code' => 'guard.somethingNew', 'message' => 'Whatever']);

        $result = arkyaguard_CreateAccount($this->params());

        self::assertStringContainsString('refusé', $result);
        self::assertStringContainsString('(guard.somethingNew)', $result);
    }

    public function testMessagesFollowTheSystemLanguage(): void
    {
        $GLOBALS['CONFIG'] = ['Language' => 'english'];
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('POST', 'ips', 409, ['code' => 'guard.hostingLimit', 'message' => 'IP limit reached']);

        self::assertStringContainsString('IP limit', arkyaguard_CreateAccount($this->params()));
    }

    public function testMissingScopeNamesTheScope(): void
    {
        $this->api->on('GET', 'ips', 403, ['code' => 'guard.scopeMissing', 'message' => 'Missing scope', 'missing' => ['guard.ips:read']]);

        $result = arkyaguard_CreateAccount($this->params());

        self::assertStringContainsString('guard.ips:read', $result);
    }

    public function testCreateAccountPicksTheOnlyTunnelAndSendsNoPortWithoutDefaultPort(): void
    {
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('GET', 'tunnels', 200, [$this->tunnel(['id' => 'tun_only'])]);
        $this->api->on('POST', 'ips', 201, $this->ip());

        self::assertSame('success', arkyaguard_CreateAccount($this->params(['configoption2' => '', 'configoption4' => ''])));

        $body = json_decode($this->api->calls('POST', 'ips')[0]['body'], true);
        self::assertSame('tun_only', $body['tunnelId']);
        self::assertSame([], $body['ports']);
    }

    public function testCreateAccountAsksForATunnelWhenSeveralExist(): void
    {
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('GET', 'tunnels', 200, [$this->tunnel(), $this->tunnel(['id' => 'tun_2'])]);

        $result = arkyaguard_CreateAccount($this->params(['configoption2' => '']));

        self::assertStringContainsString('tunnel', $result);
        self::assertSame([], $this->api->calls('POST', 'ips'));
    }

    public function testCreateAccountRefusesAnInvalidDefaultPort(): void
    {
        $result = arkyaguard_CreateAccount($this->params(['configoption4' => '70000']));

        self::assertStringContainsString('port', $result);
        self::assertSame([], $this->api->requests);
    }

    public function testSuspendPausesTheIp(): void
    {
        $this->api->on('POST', 'ips/hip_1/pause', 200, $this->ip(['status' => 'PAUSED']));

        self::assertSame('success', arkyaguard_SuspendAccount($this->params(['link' => 'hip_1'])));
        self::assertCount(1, $this->api->calls('POST', 'ips/hip_1/pause'));
    }

    public function testACloneWithEmptiedTablesIgnoresTheDisplayFieldAndTouchesNothing(): void
    {
        Capsule::$tables['mod_arkyaguard_settings'] = [];
        Capsule::$tables['tblhosting'][0]['dedicatedip'] = '177.177.255.176';
        Capsule::$tables['tblcustomfieldsvalues'][] = ['fieldid' => 9, 'relid' => 42, 'value' => 'hip_prod'];
        $this->api->on('GET', 'ips', 200, [$this->ip(['id' => 'hip_prod', 'label' => 'Léa Martin · service #42 · ffffffffffff'])]);

        self::assertStringContainsString('Aucune IP protégée', arkyaguard_SuspendAccount($this->params()));
        self::assertStringContainsString('Aucune IP protégée', arkyaguard_UnsuspendAccount($this->params()));
        self::assertStringContainsString('Aucune IP protégée', arkyaguard_ChangePackage($this->params()));
        self::assertSame('success', arkyaguard_TerminateAccount($this->params()));
        self::assertSame('success', arkyaguard_UsageUpdate($this->serverParams()));

        self::assertSame(['GET'], array_values(array_unique(array_column($this->api->requests, 'method'))));
        self::assertSame([], $this->api->calls('DELETE', 'ips/hip_prod'));
        self::assertSame([], $this->api->calls('POST', 'ips/hip_prod/pause'));
        self::assertEmpty($this->storedId());
    }

    public function testSuspendOfAnIpSuspendedUpstreamSucceedsAndPausesAtTheNextUsageRun(): void
    {
        $this->api->on('POST', 'ips/hip_1/pause', 409, ['code' => 'guard.suspended', 'message' => 'Suspended']);

        $result = arkyaguard_SuspendAccount($this->params(['link' => 'hip_1']));

        self::assertSame('success', $result);
        self::assertSame('pause', Capsule::$tables['mod_arkyaguard_services'][0]['pending']);

        $this->api = new RoutedTransport();
        $this->api->on('POST', 'ips/hip_1/pause', 200, $this->ip(['status' => 'PAUSED']));
        $this->api->on('GET', 'ips/hip_1/volume', 200, $this->volume(1_000_000, 3_000_000_000_000));

        self::assertSame('success', arkyaguard_UsageUpdate($this->serverParams()));
        self::assertCount(1, $this->api->calls('POST', 'ips/hip_1/pause'));
        self::assertSame('', Capsule::$tables['mod_arkyaguard_services'][0]['pending']);
    }

    public function testUnsuspendWhileSuspendedUpstreamResumesAtTheNextUsageRun(): void
    {
        $this->api->on('POST', 'ips/hip_1/resume', 409, ['code' => 'guard.suspended', 'message' => 'Suspended']);

        self::assertSame('success', arkyaguard_UnsuspendAccount($this->params(['link' => 'hip_1'])));
        self::assertSame('resume', Capsule::$tables['mod_arkyaguard_services'][0]['pending']);

        $this->api = new RoutedTransport();
        $this->api->on('POST', 'ips/hip_1/resume', 409, ['code' => 'guard.suspended', 'message' => 'Suspended']);
        $this->api->on('GET', 'ips/hip_1/volume', 200, $this->volume(1_000_000, 3_000_000_000_000));

        arkyaguard_UsageUpdate($this->serverParams());

        self::assertSame('resume', Capsule::$tables['mod_arkyaguard_services'][0]['pending']);
        self::assertSame(1, Capsule::$tables['tblhosting'][0]['bwusage']);
    }

    public function testSuspendWithoutLinkedIpIsExplained(): void
    {
        $result = arkyaguard_SuspendAccount($this->params());

        self::assertStringContainsString('Aucune IP protégée', $result);
        self::assertSame([], $this->api->requests);
    }

    public function testUnsuspendResumesTheIp(): void
    {
        $this->api->on('POST', 'ips/hip_1/resume', 200, $this->ip());

        self::assertSame('success', arkyaguard_UnsuspendAccount($this->params(['link' => 'hip_1'])));
        self::assertCount(1, $this->api->calls('POST', 'ips/hip_1/resume'));
    }

    public function testTerminateReleasesTheIpAndClearsTheService(): void
    {
        Capsule::$tables['tblhosting'][0]['dedicatedip'] = '177.177.255.176';
        Capsule::$tables['tblcustomfieldsvalues'][] = ['fieldid' => 9, 'relid' => 42, 'value' => 'hip_1'];
        $this->api->on('DELETE', 'ips/hip_1', 204);

        self::assertSame('success', arkyaguard_TerminateAccount($this->params(['link' => 'hip_1'])));

        self::assertCount(1, $this->api->calls('DELETE', 'ips/hip_1'));
        self::assertSame('', $this->hosting()['dedicatedip']);
        self::assertSame('', $this->storedId());
        self::assertSame('', $this->fieldValue());
    }

    public function testTerminateTwiceSucceedsWhenTheIpIsAlreadyReleased(): void
    {
        $this->api->on('DELETE', 'ips/hip_1', 204);
        $this->api->on('GET', 'ips', 200, []);
        $params = $this->params(['link' => 'hip_1']);

        self::assertSame('success', arkyaguard_TerminateAccount($params));
        self::assertSame('success', arkyaguard_TerminateAccount($params));
        self::assertCount(1, $this->api->calls('DELETE', 'ips/hip_1'));
    }

    public function testTerminateOfAnIpReleasedElsewhereSucceeds(): void
    {
        $this->api->on('DELETE', 'ips/hip_1', 404, ['code' => 'guard.hostedNotFound', 'message' => 'Not found']);

        self::assertSame('success', arkyaguard_TerminateAccount($this->params(['link' => 'hip_1'])));
        self::assertSame('', $this->storedId());
    }

    public function testTerminateWithoutLinkedIpRecoversByLabelOrSucceeds(): void
    {
        $this->api->on('GET', 'ips', 200, [$this->ip(['id' => 'hip_other', 'label' => 'Autre · service #4 · 0f1e2d3c4b5a'])]);

        self::assertSame('success', arkyaguard_TerminateAccount($this->params()));
        self::assertSame([], $this->api->calls('DELETE', 'ips/hip_other'));
    }

    public function testTerminateOfAnIpSuspendedForAbuseIsExplained(): void
    {
        $this->api->on('DELETE', 'ips/hip_1', 409, ['code' => 'guard.suspended', 'message' => 'Suspended']);

        $result = arkyaguard_TerminateAccount($this->params(['link' => 'hip_1']));

        self::assertStringContainsString('(guard.suspended)', $result);
    }

    public function testChangePackageSetsTheFormulaAndTheOverageOfTheNewProduct(): void
    {
        $this->api->on('PUT', 'ips/hip_1/formula', 200, $this->ip(['formula' => 'STANDARD', 'overage' => 'throttle']));
        $this->api->on('PUT', 'ips/hip_1/overage', 200, $this->ip(['formula' => 'STANDARD', 'overage' => 'overage']));

        $result = arkyaguard_ChangePackage($this->params([
            'link' => 'hip_1',
            'configoption1' => 'STANDARD',
            'configoption6' => 'overage',
        ]));

        self::assertSame('success', $result);
        self::assertSame(['formula' => 'STANDARD'], json_decode($this->api->calls('PUT', 'ips/hip_1/formula')[0]['body'], true));
        self::assertSame(['overage' => 'overage'], json_decode($this->api->calls('PUT', 'ips/hip_1/overage')[0]['body'], true));
    }

    public function testChangePackageKeepsTheOverageWhenUnchanged(): void
    {
        $this->api->on('PUT', 'ips/hip_1/formula', 200, $this->ip());

        self::assertSame('success', arkyaguard_ChangePackage($this->params(['link' => 'hip_1'])));
        self::assertSame([], $this->api->calls('PUT', 'ips/hip_1/overage'));
    }

    public function testChangePackageTooSoonIsExplained(): void
    {
        $this->api->on('PUT', 'ips/hip_1/formula', 409, ['code' => 'guard.formulaTooFast', 'message' => 'Too fast']);

        $result = arkyaguard_ChangePackage($this->params(['link' => 'hip_1']));

        self::assertStringContainsString('(guard.formulaTooFast)', $result);
    }

    public function testClientAreaShowsAnIpSuspendedForBalanceAsSuspended(): void
    {
        $this->api->on('GET', 'ips/hip_1', 200, $this->ip([
            'status' => 'SUSPENDED',
            'suspended' => ['reason' => 'balance', 'at' => '2026-11-28T10:00:00.000Z'],
        ]));
        $this->api->on('GET', 'ips/hip_1/attacks', 200, ['items' => [], 'nextCursor' => null]);
        $this->api->on('POST', 'links', 201, ['url' => 'https://status.example.net/l/tok1', 'expiresAt' => '2026-11-28T11:00:00.000Z']);

        $out = arkyaguard_ClientArea($this->params(['link' => 'hip_1']));

        self::assertSame('templates/clientarea.tpl', $out['tabOverviewModuleOutputTemplate']);
        $guard = $out['templateVariables']['guard'];
        self::assertSame('suspended', $guard['status']);
        self::assertSame('Suspendue', $guard['statusLabel']);
        self::assertSame('177.177.255.176', $guard['ip']);
        self::assertSame('https://status.example.net/l/tok1', $guard['frameUrl']);
        self::assertSame(['ipId' => 'hip_1', 'port' => 25565, 'ttlSeconds' => 3600], json_decode($this->api->calls('POST', 'links')[0]['body'], true));
        self::assertStringNotContainsString(self::KEY, json_encode($out));
        self::assertStringNotContainsStringIgnoringCase('arkya', json_encode($out['templateVariables'], JSON_UNESCAPED_UNICODE));
    }

    public function testClientAreaShowsAPausedIpAsSuspended(): void
    {
        $this->api->on('GET', 'ips/hip_1', 200, $this->ip(['status' => 'PAUSED']));
        $this->api->on('GET', 'ips/hip_1/attacks', 200, ['items' => [], 'nextCursor' => null]);
        $this->api->on('POST', 'links', 201, ['url' => 'https://status.example.net/l/tok1', 'expiresAt' => '2026-11-28T11:00:00.000Z']);

        $guard = arkyaguard_ClientArea($this->params(['link' => 'hip_1']))['templateVariables']['guard'];

        self::assertSame('suspended', $guard['status']);
    }

    public function testClientAreaStates(): void
    {
        $cases = [
            'attack' => [$this->ip(), [['id' => 'a1', 'startedAt' => '2026-11-28T09:00:00.000Z', 'endedAt' => null]]],
            'limited' => [$this->ip(['limited' => ['reason' => 'volume', 'since' => '2026-11-28T09:00:00.000Z', 'until' => null]]), []],
            'protected' => [$this->ip(), [['id' => 'a1', 'startedAt' => '2026-11-27T09:00:00.000Z', 'endedAt' => '2026-11-27T09:10:00.000Z']]],
            'pending' => [$this->ip(['served' => false]), []],
        ];
        foreach ($cases as $expected => [$ip, $attacks]) {
            $this->api = new RoutedTransport();
            $_SESSION = [];
            $this->api->on('GET', 'ips/hip_1', 200, $ip);
            $this->api->on('GET', 'ips/hip_1/attacks', 200, ['items' => $attacks, 'nextCursor' => null]);
            $this->api->on('POST', 'links', 201, ['url' => 'https://status.example.net/l/tok1', 'expiresAt' => '2026-11-28T11:00:00.000Z']);

            $guard = arkyaguard_ClientArea($this->params(['link' => 'hip_1']))['templateVariables']['guard'];

            self::assertSame($expected, $guard['status'], $expected);
        }
    }

    public function testClientAreaStillShowsTheStateWithoutStatsScope(): void
    {
        $this->api->on('GET', 'ips/hip_1', 200, $this->ip());
        $this->api->on('GET', 'ips/hip_1/attacks', 403, ['code' => 'guard.scopeMissing', 'message' => 'Missing', 'missing' => ['guard.stats:read']]);
        $this->api->on('POST', 'links', 201, ['url' => 'https://status.example.net/l/tok1', 'expiresAt' => '2026-11-28T11:00:00.000Z']);

        $guard = arkyaguard_ClientArea($this->params(['link' => 'hip_1']))['templateVariables']['guard'];

        self::assertSame('protected', $guard['status']);
    }

    public function testClientAreaReusesTheLinkFor50MinutesThenRenewsIt(): void
    {
        $this->api->on('GET', 'ips/hip_1', 200, $this->ip());
        $this->api->on('GET', 'ips/hip_1/attacks', 200, ['items' => [], 'nextCursor' => null]);
        $this->api->on('POST', 'links', 201, ['url' => 'https://status.example.net/l/tok1', 'expiresAt' => '2026-11-28T11:00:00.000Z']);
        $this->api->on('POST', 'links', 201, ['url' => 'https://status.example.net/l/tok2', 'expiresAt' => '2026-11-28T12:00:00.000Z']);
        $params = $this->params(['link' => 'hip_1']);

        $first = arkyaguard_ClientArea($params)['templateVariables']['guard']['frameUrl'];
        $this->advance(49 * 60);
        $second = arkyaguard_ClientArea($params)['templateVariables']['guard']['frameUrl'];
        $this->advance(2 * 60);
        $third = arkyaguard_ClientArea($params)['templateVariables']['guard']['frameUrl'];

        self::assertSame('https://status.example.net/l/tok1', $first);
        self::assertSame($first, $second);
        self::assertSame('https://status.example.net/l/tok2', $third);
        self::assertCount(2, $this->api->calls('POST', 'links'));
    }

    public function testClientAreaOnApiErrorShowsAPlainUnavailableMessage(): void
    {
        $this->api->on('GET', 'ips/hip_1', 503, ['code' => 'guard.internal', 'message' => 'Internal details here']);

        $guard = arkyaguard_ClientArea($this->params(['link' => 'hip_1']))['templateVariables']['guard'];

        self::assertSame('unavailable', $guard['status']);
        self::assertNull($guard['frameUrl']);
        self::assertStringNotContainsString('guard.internal', json_encode($guard));
        self::assertStringNotContainsString('Internal details', json_encode($guard));
    }

    public function testClientAreaWithoutLinkedIpCallsNothing(): void
    {
        $guard = arkyaguard_ClientArea($this->params())['templateVariables']['guard'];

        self::assertSame('unavailable', $guard['status']);
        self::assertSame([], $this->api->requests);
    }

    public function testClientAreaFollowsTheClientLanguage(): void
    {
        $this->api->on('GET', 'ips/hip_1', 200, $this->ip(['status' => 'PAUSED']));
        $this->api->on('GET', 'ips/hip_1/attacks', 200, ['items' => [], 'nextCursor' => null]);
        $this->api->on('POST', 'links', 201, ['url' => 'https://status.example.net/l/tok1', 'expiresAt' => '2026-11-28T11:00:00.000Z']);

        $guard = arkyaguard_ClientArea($this->params([
            'link' => 'hip_1',
            'clientsdetails' => ['language' => 'english'],
        ]))['templateVariables']['guard'];

        self::assertSame('Suspended', $guard['statusLabel']);
    }

    public function testUsageUpdateWritesTheMonthVolumeInMegabytes(): void
    {
        Capsule::$tables['tblhosting'][] = ['id' => 43, 'server' => 1, 'packageid' => 3, 'domainstatus' => 'Suspended', 'dedicatedip' => '', 'bwusage' => 0, 'bwlimit' => 0];
        Capsule::$tables['tblhosting'][] = ['id' => 44, 'server' => 1, 'packageid' => 3, 'domainstatus' => 'Active', 'dedicatedip' => '', 'bwusage' => 5, 'bwlimit' => 5];
        Capsule::$tables['tblhosting'][] = ['id' => 45, 'server' => 2, 'packageid' => 3, 'domainstatus' => 'Active', 'dedicatedip' => '', 'bwusage' => 0, 'bwlimit' => 0];
        Capsule::$tables['tblhosting'][] = ['id' => 46, 'server' => 1, 'packageid' => 3, 'domainstatus' => 'Active', 'dedicatedip' => '', 'bwusage' => 7, 'bwlimit' => 7];
        $this->linkService('hip_1', 42);
        $this->linkService('hip_2', 43);
        $this->linkService('hip_3', 45);
        $this->linkService('hip_4', 46);
        $this->api->on('GET', 'ips/hip_1/volume', 200, $this->volume(1_500_000_000_000, 3_000_000_000_000));
        $this->api->on('GET', 'ips/hip_2/volume', 200, $this->volume(2_499_999, 10_000_000_000_000));
        $this->api->on('GET', 'ips/hip_4/volume', 503, ['code' => 'guard.internal', 'message' => 'Down']);

        arkyaguard_UsageUpdate(['serverid' => 1, 'serverpassword' => self::KEY, 'serverhostname' => '']);

        $rows = array_column(Capsule::$tables['tblhosting'], null, 'id');
        self::assertSame(1_500_000, $rows[42]['bwusage']);
        self::assertSame(3_000_000, $rows[42]['bwlimit']);
        self::assertSame(2, $rows[43]['bwusage']);
        self::assertSame(10_000_000, $rows[43]['bwlimit']);
        self::assertSame(5, $rows[44]['bwusage']);
        self::assertSame(0, $rows[45]['bwusage']);
        self::assertSame(7, $rows[46]['bwusage']);
        self::assertArrayHasKey('lastupdate', $rows[42]);
        self::assertSame([], $this->api->calls('GET', 'ips/hip_3/volume'));
    }

    public function testAdminTabShowsIpTunnelFormulaStateAndAnEscapedLink(): void
    {
        $this->api->on('GET', 'ips/hip_1', 200, $this->ip(['limited' => ['reason' => 'balance', 'since' => '2026-11-28T09:00:00.000Z', 'until' => null]]));
        $this->api->on('POST', 'links', 201, ['url' => 'https://status.example.net/l/tok"1', 'expiresAt' => '2026-11-28T11:00:00.000Z']);

        $fields = arkyaguard_AdminServicesTabFields($this->params(['link' => 'hip_1']));
        $text = implode("\n", $fields);

        self::assertStringContainsString('177.177.255.176', $text);
        self::assertStringContainsString('edge-paris (GRE)', $text);
        self::assertStringContainsString('Pro', $text);
        self::assertStringContainsString('Limitée', $text);
        self::assertStringContainsString('href="https://status.example.net/l/tok&quot;1"', $text);
        self::assertStringContainsString('rel="noopener noreferrer"', $text);
        self::assertStringNotContainsString(self::KEY, $text);
    }

    public function testAdminTabWithoutLinkedIpSaysSo(): void
    {
        $fields = arkyaguard_AdminServicesTabFields($this->params());

        self::assertStringContainsString('Aucune', implode("\n", $fields));
        self::assertSame([], $this->api->requests);
    }

    public function testEveryApiCallIsLoggedWithTheKeyMasked(): void
    {
        $this->api->on('POST', 'ips/hip_1/pause', 200, $this->ip(['status' => 'PAUSED']));

        arkyaguard_SuspendAccount($this->params(['link' => 'hip_1']));

        self::assertNotEmpty($GLOBALS['moduleLog']);
        foreach ($GLOBALS['moduleLog'] as $entry) {
            self::assertSame('arkyaguard', $entry['module']);
            self::assertContains(self::KEY, $entry['replace']);
            self::assertStringNotContainsString(self::KEY, json_encode([$entry['request'], $entry['response'], $entry['processed']]));
        }
    }

    public function testClientVisibleTextsNeverNameTheProvider(): void
    {
        $dir = dirname(__DIR__) . '/modules/servers/arkyaguard';
        foreach (['french', 'english'] as $language) {
            $_LANG = [];
            include $dir . '/lang/' . $language . '.php';
            foreach ($_LANG as $key => $value) {
                if (str_starts_with($key, 'arkyaguard_client_')) {
                    self::assertStringNotContainsStringIgnoringCase('arkya', $value, $key);
                }
            }
        }
        $template = (string) file_get_contents($dir . '/templates/clientarea.tpl');
        self::assertStringNotContainsStringIgnoringCase('arkya', $template);
        self::assertStringContainsString('referrerpolicy="no-referrer"', $template);
    }

    public function testBothLanguagesHaveTheSameKeys(): void
    {
        $dir = dirname(__DIR__) . '/modules/servers/arkyaguard/lang/';
        $_LANG = [];
        include $dir . 'french.php';
        $french = array_keys($_LANG);
        $_LANG = [];
        include $dir . 'english.php';
        $english = array_keys($_LANG);
        sort($french);
        sort($english);

        self::assertSame($french, $english);
    }

    public function testChangePackageToAProductWithoutTheFieldKeepsTheLink(): void
    {
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('POST', 'ips', 201, $this->ip(['formula' => 'STANDARD']));
        self::assertSame('success', arkyaguard_CreateAccount($this->params(['configoption1' => 'STANDARD'])));

        Capsule::$tables['tblhosting'][0]['packageid'] = 4;
        $pro = ['pid' => 4, 'customfields' => [], 'configoption1' => 'PRO'];
        $this->api->on('PUT', 'ips/hip_1/formula', 200, $this->ip());
        $this->api->on('POST', 'ips/hip_1/pause', 200, $this->ip(['status' => 'PAUSED']));
        $this->api->on('POST', 'ips/hip_1/resume', 200, $this->ip());
        $this->api->on('GET', 'ips/hip_1/volume', 200, $this->volume(2_000_000_000, 10_000_000_000_000));

        self::assertSame('success', arkyaguard_ChangePackage($this->params($pro)));
        self::assertSame(['formula' => 'PRO'], json_decode($this->api->calls('PUT', 'ips/hip_1/formula')[0]['body'], true));
        self::assertSame('success', arkyaguard_SuspendAccount($this->params($pro)));
        self::assertSame('success', arkyaguard_UnsuspendAccount($this->params($pro)));
        self::assertSame('success', arkyaguard_UsageUpdate($this->serverParams()));
        self::assertSame(2_000, $this->hosting()['bwusage']);
        self::assertSame(10_000_000, $this->hosting()['bwlimit']);
        $proField = array_values(array_filter(Capsule::$tables['tblcustomfields'], static fn (array $field): bool => $field['relid'] === 4));
        self::assertCount(1, $proField);
        self::assertSame('on', $proField[0]['adminonly']);
        $shown = array_values(array_filter(Capsule::$tables['tblcustomfieldsvalues'], static fn (array $row): bool => $row['fieldid'] === $proField[0]['id']));
        self::assertSame('hip_1', $shown[0]['value']);
    }

    public function testUsageUpdateSpreadsItsCallsAndWaitsOutRateLimits(): void
    {
        $this->manyServices(300);
        $this->api->limiter = $this->perMinuteLimit(50);

        $result = arkyaguard_UsageUpdate($this->serverParams());

        self::assertSame('success', $result);
        foreach (Capsule::$tables['tblhosting'] as $row) {
            self::assertSame($row['id'], $row['bwusage'], 'service ' . $row['id']);
        }
        self::assertGreaterThanOrEqual(300 * Module::USAGE_PACE_MS, array_sum($this->sleeps));
        self::assertNotEmpty(array_filter($this->sleeps, static fn (int $ms): bool => $ms > 5_000));
    }

    public function testUsageUpdateStopsWithinItsBudgetReportsAndResumesFromTheCursor(): void
    {
        $this->manyServices(300);
        $this->api->limiter = $this->perMinuteLimit(10);

        $first = arkyaguard_UsageUpdate($this->serverParams());

        self::assertStringContainsString('pas encore mis à jour', $first);
        $updated = array_filter(Capsule::$tables['tblhosting'], static fn (array $row): bool => $row['bwusage'] > 0);
        self::assertGreaterThan(100, count($updated));
        self::assertLessThan(300, count($updated));
        $cursor = Capsule::$tables['mod_arkyaguard_settings'][1]['value'];
        self::assertSame((string) count($updated), $cursor);

        $this->advance(3600);
        $before = count($this->api->requests);
        arkyaguard_UsageUpdate($this->serverParams());

        foreach (Capsule::$tables['tblhosting'] as $row) {
            self::assertSame($row['id'], $row['bwusage'], 'service ' . $row['id']);
        }
        self::assertSame('ips/hip_' . ((int) $cursor + 1) . '/volume', $this->api->requests[$before]['path']);
    }

    public function testUsageUpdateReportsServicesThatFailed(): void
    {
        Capsule::$tables['mod_arkyaguard_services'] = [['serviceid' => 42, 'ip_id' => 'hip_1', 'installation' => self::INSTALLATION, 'pending' => '', 'lock_until' => 0, 'updated_at' => 0]];
        $this->api->on('GET', 'ips/hip_1/volume', 403, ['code' => 'guard.scopeMissing', 'message' => 'Missing', 'missing' => ['guard.stats:read']]);

        $result = arkyaguard_UsageUpdate($this->serverParams());

        self::assertStringContainsString('1 service(s) sur 1', $result);
        self::assertStringContainsString('guard.stats:read', $result);
    }

    public function testRecoveryIgnoresIpsOfAnotherInstallationSharingTheAccount(): void
    {
        $production = $this->ip(['id' => 'hip_prod', 'name' => 'service-42', 'label' => 'Client prod · service #42 · ffffffffffff']);
        $this->api->on('GET', 'ips', 200, [$production]);
        $this->api->on('POST', 'ips', 201, $this->ip(['id' => 'hip_pre', 'ip' => '177.177.255.190', 'name' => 'service-42']));

        self::assertSame('success', arkyaguard_TerminateAccount($this->params(['domain' => ''])));
        self::assertSame([], $this->api->calls('DELETE', 'ips/hip_prod'));

        self::assertSame('success', arkyaguard_CreateAccount($this->params(['domain' => ''])));
        self::assertCount(1, $this->api->calls('POST', 'ips'));
        self::assertSame('hip_pre', $this->storedId());
    }

    public function testInstallationIdIsGeneratedOnceAndStored(): void
    {
        Capsule::$tables['mod_arkyaguard_settings'] = [];
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('POST', 'ips', 201, $this->ip());

        arkyaguard_CreateAccount($this->params());

        $installation = Capsule::$tables['mod_arkyaguard_settings'][0]['value'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $installation);
        $label = json_decode($this->api->calls('POST', 'ips')[0]['body'], true)['label'];
        self::assertStringEndsWith(' · service #42 · ' . substr(str_replace('-', '', $installation), 0, 12), $label);
        self::assertCount(1, Capsule::$tables['mod_arkyaguard_settings']);
    }

    public function testASecondCreationWhileOneRunsIsRefused(): void
    {
        Capsule::$tables['mod_arkyaguard_services'] = [['serviceid' => 42, 'ip_id' => '', 'installation' => self::INSTALLATION, 'pending' => '', 'lock_until' => intdiv($this->clockMs, 1000) + 60, 'updated_at' => 0]];

        $result = arkyaguard_CreateAccount($this->params());

        self::assertStringContainsString('déjà en cours', $result);
        self::assertSame([], $this->api->requests);

        $this->advance(61);
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('POST', 'ips', 201, $this->ip());
        self::assertSame('success', arkyaguard_CreateAccount($this->params()));
        self::assertSame(0, Capsule::$tables['mod_arkyaguard_services'][0]['lock_until']);
    }

    public function testADeadlockOnTheCreationLockMeansAlreadyRunning(): void
    {
        FakeConnection::$failure = new FakeQueryException('Deadlock found when trying to get lock', '40001', 1213);

        self::assertStringContainsString('déjà en cours', arkyaguard_CreateAccount($this->params()));
        self::assertSame([], $this->api->requests);
    }

    public function testOtherDatabaseErrorsOnTheCreationLockAreReportedAsSuch(): void
    {
        FakeConnection::$failure = new FakeQueryException("Table 'whmcs.mod_arkyaguard_services' is read only", 'HY000', 1036);

        $result = arkyaguard_CreateAccount($this->params());

        self::assertStringNotContainsString('déjà en cours', $result);
        self::assertStringContainsString('Erreur de la base WHMCS', $result);
        self::assertStringContainsString('read only', $result);
        self::assertSame([], $this->api->requests);
    }

    public function testClientAreaCachesTheStateFor60Seconds(): void
    {
        $this->api->on('GET', 'ips/hip_1', 200, $this->ip());
        $this->api->on('GET', 'ips/hip_1/attacks', 200, ['items' => [], 'nextCursor' => null]);
        $this->api->on('POST', 'links', 201, ['url' => 'https://status.example.net/l/tok1', 'expiresAt' => '2026-11-28T11:00:00.000Z']);
        $params = $this->params(['link' => 'hip_1']);

        arkyaguard_ClientArea($params);
        $this->advance(59);
        arkyaguard_ClientArea($params);
        self::assertCount(1, $this->api->calls('GET', 'ips/hip_1'));

        $this->advance(2);
        arkyaguard_ClientArea($params);
        self::assertCount(2, $this->api->calls('GET', 'ips/hip_1'));
    }

    public function testClientAreaNeverWaitsOnARateLimit(): void
    {
        $this->api->on('GET', 'ips/hip_1', 429, ['code' => 'guard.rateLimited', 'message' => 'Slow down'], ['Retry-After' => '2']);

        $guard = arkyaguard_ClientArea($this->params(['link' => 'hip_1']))['templateVariables']['guard'];

        self::assertSame('unavailable', $guard['status']);
        self::assertSame([], $this->sleeps);
        self::assertCount(1, $this->api->calls('GET', 'ips/hip_1'));
    }

    public function testSignedLinkIsMaskedInTheModuleLog(): void
    {
        $this->api->on('GET', 'ips/hip_1', 200, $this->ip());
        $this->api->on('GET', 'ips/hip_1/attacks', 200, ['items' => [], 'nextCursor' => null]);
        $this->api->on('POST', 'links', 201, ['url' => 'https://status.example.net/l/secret-token/x', 'expiresAt' => '2026-11-28T11:00:00.000Z']);

        arkyaguard_ClientArea($this->params(['link' => 'hip_1']));

        $link = array_values(array_filter($GLOBALS['moduleLog'], static fn (array $entry): bool => $entry['action'] === 'Link'));
        self::assertCount(1, $link);
        self::assertStringNotContainsString('secret-token', $link[0]['response']);
        self::assertContains('https://status.example.net/l/secret-token/x', $link[0]['replace']);
    }

    public function testPlainHttpHostnameIsRefused(): void
    {
        $result = arkyaguard_TestConnection($this->params(['serverhostname' => 'http://api.example.net']));

        self::assertFalse($result['success']);
        self::assertStringContainsString('https://', $result['error']);
        self::assertSame([], $this->api->requests);
    }

    public function testLabelAndNameAreCutInUtf16UnitsLikeTheApi(): void
    {
        $this->api->on('GET', 'ips', 200, []);
        $this->api->on('POST', 'ips', 201, $this->ip());

        arkyaguard_CreateAccount($this->params([
            'domain' => str_repeat('é', 50) . str_repeat('😀', 20),
            'clientsdetails' => ['companyname' => str_repeat('😀', 100)],
        ]));

        $body = json_decode($this->api->calls('POST', 'ips')[0]['body'], true);
        self::assertLessThanOrEqual(120, intdiv(strlen(mb_convert_encoding($body['label'], 'UTF-16LE', 'UTF-8')), 2));
        self::assertLessThanOrEqual(60, intdiv(strlen(mb_convert_encoding($body['name'], 'UTF-16LE', 'UTF-8')), 2));
        self::assertStringEndsWith(self::MARKER, $body['label']);
        self::assertSame(str_repeat('é', 50) . str_repeat('😀', 5), $body['name']);
    }

    public function testAdminTextsFollowTheAdminLanguage(): void
    {
        $_SESSION['adminid'] = 1;
        Capsule::$tables['tbladmins'] = [['id' => 1, 'language' => 'english']];
        $this->api->on('GET', 'ips', 409, ['code' => 'guard.hostingLimit', 'message' => 'Limit']);

        self::assertArrayHasKey('Protected IP', arkyaguard_AdminServicesTabFields($this->params()));
        self::assertArrayHasKey('Plan', arkyaguard_ConfigOptions());
        self::assertStringContainsString('IP limit', arkyaguard_CreateAccount($this->params()));
    }

    private function serverParams(): array
    {
        return ['serverid' => 1, 'serverpassword' => self::KEY, 'serverhostname' => ''];
    }

    private function manyServices(int $count): void
    {
        Capsule::$tables['tblhosting'] = [];
        Capsule::$tables['mod_arkyaguard_services'] = [];
        for ($id = 1; $id <= $count; $id++) {
            Capsule::$tables['tblhosting'][] = ['id' => $id, 'server' => 1, 'packageid' => 3, 'domainstatus' => 'Active', 'dedicatedip' => '', 'bwusage' => 0, 'bwlimit' => 0];
            Capsule::$tables['mod_arkyaguard_services'][] = ['serviceid' => $id, 'ip_id' => 'hip_' . $id, 'installation' => self::INSTALLATION, 'pending' => '', 'lock_until' => 0, 'updated_at' => 0];
            $this->api->on('GET', 'ips/hip_' . $id . '/volume', 200, $this->volume($id * 1_000_000, 3_000_000_000_000));
        }
    }

    private function perMinuteLimit(int $perMinute): \Closure
    {
        $windows = [];

        return function (string $method, string $path) use (&$windows, $perMinute): ?array {
            $now = intdiv($this->clockMs, 1000);
            $window = intdiv($now, 60);
            $windows[$window] = ($windows[$window] ?? 0) + 1;
            if ($windows[$window] <= $perMinute) {
                return null;
            }

            return [
                'status' => 429,
                'headers' => ['Retry-After' => (string) (60 - $now % 60)],
                'body' => json_encode(['code' => 'guard.rateLimited', 'message' => 'Too many requests']),
            ];
        };
    }

    private function params(array $override = []): array
    {
        $base = [
            'serviceid' => 42,
            'userid' => 7,
            'pid' => 3,
            'serverid' => 1,
            'domain' => 'srv-42.example.net',
            'serverhostname' => '',
            'serverpassword' => self::KEY,
            'serveraccesshash' => '',
            'configoption1' => 'PRO',
            'configoption2' => 'tun_1',
            'configoption3' => 'minecraft-java',
            'configoption4' => '25565',
            'configoption5' => 'tcp',
            'configoption6' => 'throttle',
            'customfields' => [],
            'clientsdetails' => ['firstname' => 'Léa', 'lastname' => 'Martin', 'companyname' => '', 'language' => 'french'],
        ];
        foreach ($override as $key => $value) {
            if ($key === 'link') {
                $this->linkService($value, (int) ($override['serviceid'] ?? 42));
                continue;
            }
            $base[$key] = $value;
        }

        return $base;
    }

    private function linkService(string $ipId, int $serviceId = 42): void
    {
        foreach (Capsule::$tables['mod_arkyaguard_services'] ?? [] as $index => $row) {
            if ((int) $row['serviceid'] === $serviceId) {
                Capsule::$tables['mod_arkyaguard_services'][$index]['ip_id'] = $ipId;

                return;
            }
        }
        Capsule::$tables['mod_arkyaguard_services'][] = ['serviceid' => $serviceId, 'ip_id' => $ipId, 'installation' => self::INSTALLATION, 'pending' => '', 'lock_until' => 0, 'updated_at' => 0];
    }

    private function ip(array $override = []): array
    {
        return array_merge([
            'id' => 'hip_1',
            'ip' => '177.177.255.176',
            'name' => 'srv-42.example.net',
            'label' => 'Léa Martin' . self::MARKER,
            'formula' => 'PRO',
            'status' => 'ACTIVE',
            'basePriceMillicents' => 24990,
            'discountPct' => 0,
            'priceMillicents' => 24990,
            'overage' => 'throttle',
            'tunnel' => ['id' => 'tun_1', 'name' => 'edge-paris', 'kind' => 'gre'],
            'ports' => [['from' => 25565, 'to' => 25565, 'proto' => 'tcp', 'profile' => 'minecraft-java']],
            'prudenceUntil' => null,
            'served' => true,
            'limited' => null,
            'suspended' => null,
            'createdAt' => '2026-11-28T09:00:00.000Z',
        ], $override);
    }

    private function tunnel(array $override = []): array
    {
        return array_merge([
            'id' => 'tun_1',
            'name' => 'edge-paris',
            'kind' => 'gre',
            'remoteIp' => '203.0.113.7',
            'keyless' => false,
            'endpoint' => ['ip' => '198.51.100.1', 'port' => null],
            'innerFront' => '100.126.0.0',
            'innerPeer' => '100.126.0.1',
            'state' => 'up',
            'lastSeenAt' => null,
            'error' => null,
            'ipIds' => [],
        ], $override);
    }

    private function volume(int $bytes, int $included): array
    {
        return [
            'month' => '2026-11',
            'bytes' => $bytes,
            'includedBytes' => $included,
            'overage' => 'throttle',
            'throttled' => false,
            'projectedBytes' => $bytes,
            'paidSlices' => 0,
            'history' => [],
        ];
    }

    private function hosting(): array
    {
        return Capsule::$tables['tblhosting'][0];
    }

    private function storedId(int $serviceId = 42): ?string
    {
        foreach (Capsule::$tables['mod_arkyaguard_services'] ?? [] as $row) {
            if ((int) $row['serviceid'] === $serviceId) {
                return $row['ip_id'];
            }
        }

        return null;
    }

    private function fieldValue(int $serviceId = 42): ?string
    {
        foreach (Capsule::$tables['tblcustomfieldsvalues'] ?? [] as $row) {
            if ((int) $row['relid'] === $serviceId) {
                return $row['value'];
            }
        }

        return null;
    }

    private function advance(int $seconds): void
    {
        $this->clockMs += $seconds * 1000;
    }
}
