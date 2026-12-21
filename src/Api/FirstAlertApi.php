<?php

declare(strict_types=1);

namespace IntelligenceCloud\Api;

use IntelligenceCloud\Api\Generated\FirstAlertApiBase;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\InvalidRequestError;

/**
 * First Alert operations. The location config PUT is a full replacement that clears
 * `webhook_url` when it is left out: the number helpers always resend it.
 *
 * The config's `webhook_url` and `testFirstAlertWebhook` are deprecated: the First Alert location
 * address is now a webhook carrying `first_alert_triggered` (`$ic->webhooks->createLocationWebhook`),
 * tested with `$ic->webhooks->testWebhook`. They still work until they are removed, no sooner than 90
 * days after the notice, in a new major SDK version. The monitored numbers stay on the config.
 */
final class FirstAlertApi extends FirstAlertApiBase
{
    /** The one deprecation notice the First Alert webhook address methods raise, once per process. */
    public const WEBHOOK_URL_DEPRECATION = 'The First Alert webhook address methods ($ic->intelligence->getFirstAlertWebhook, setFirstAlertWebhook, testFirstAlertWebhook and $ic->firstAlert->testFirstAlertWebhook: webhook_url and test-webhook on the First Alert configuration) are deprecated: they are removed no sooner than 90 days after the notice, in a new major SDK version. Use $ic->webhooks->createLocationWebhook with a webhook carrying first_alert_triggered, listLocationWebhooks, updateWebhook or deleteWebhook, and testWebhook; see the SDK README, "Webhooks". The monitored numbers stay on the First Alert configuration.';

    private static bool $webhookUrlWarned = false;

    /**
     * Full replacement of monitored numbers AND webhook_url. `webhook_url` must be present (null
     * clears it). Prefer the add/remove/set helpers.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>|null
     */
    public function saveFirstAlertConfig(string $locationId, #[\SensitiveParameter] array $body): ?array
    {
        if (!array_key_exists('webhook_url', $body)) {
            throw new InvalidRequestError('saveFirstAlertConfig: send webhook_url every time (null to clear). The API clears it when it is left out.');
        }
        return $this->c->call('saveFirstAlertConfig', ['locationId' => $locationId], [], $body);
    }

    /**
     * Test the alert webhook. `POST /locations/{locationId}/first-alert/config/test-webhook`. The body
     * carries the webhook address, which is a secret: it is kept out of exception traces.
     *
     * @deprecated Use `$ic->webhooks->testWebhook($webhookId)`: it sends the real event's shape, signed.
     *             Removed in the next major version.
     * @param array<string,mixed> $body
     * @return array<string,mixed>|null
     */
    public function testFirstAlertWebhook(string $locationId, #[\SensitiveParameter] array $body): ?array
    {
        self::webhookUrlNotice();
        return $this->c->call('testFirstAlertWebhook', ['locationId' => $locationId], [], $body);
    }

    /**
     * One silenced E_USER_DEPRECATED per process (`@trigger_error`), as for the After Call
     * automation methods: it reaches error handlers and logs but is never displayed.
     *
     * @internal
     */
    public static function webhookUrlNotice(): void
    {
        if (!self::$webhookUrlWarned) {
            self::$webhookUrlWarned = true;
            @trigger_error(self::WEBHOOK_URL_DEPRECATION, E_USER_DEPRECATED);
        }
    }

    /**
     * @internal Lets the SDK's own tests see the notice again; not part of the API.
     */
    public static function resetDeprecationNoticeForTests(): void
    {
        self::$webhookUrlWarned = false;
    }

    /**
     * Add numbers to First Alert at the location. Keeps the webhook URL and other numbers.
     *
     * @param iterable<string> $numbers
     * @return array<string,mixed>|null
     */
    public function addMonitoredNumbers(string $locationId, string $connectorId, iterable $numbers): ?array
    {
        $cfg = $this->config($locationId);
        return $this->save($locationId, $cfg, Mappings::edit($cfg['connector_mappings'] ?? [], $connectorId, $numbers));
    }

    /**
     * @param iterable<string> $numbers
     * @return array<string,mixed>|null
     */
    public function removeMonitoredNumbers(string $locationId, string $connectorId, iterable $numbers): ?array
    {
        $cfg = $this->config($locationId);
        return $this->save($locationId, $cfg, Mappings::edit($cfg['connector_mappings'] ?? [], $connectorId, [], $numbers));
    }

    /**
     * Replace the numbers for one connector. Keeps the webhook URL and other connectors' numbers.
     *
     * @param iterable<string> $numbers
     * @return array<string,mixed>|null
     */
    public function setMonitoredNumbers(string $locationId, string $connectorId, iterable $numbers): ?array
    {
        $cfg = $this->config($locationId);
        $others = array_values(array_filter($cfg['connector_mappings'] ?? [], static fn ($m) => ($m['connector_id'] ?? null) !== $connectorId));
        return $this->save($locationId, $cfg, Mappings::edit($others, $connectorId, $numbers));
    }

    /**
     * Route a rule to more groups (read, merge, PATCH `group_ids`).
     *
     * @param iterable<string> $groupIds
     * @return array<string,mixed>|null
     */
    public function addRuleGroups(string $locationId, string $ruleId, iterable $groupIds): ?array
    {
        return $this->updateAlertRule($locationId, $ruleId, ['group_ids' => Mappings::merge($this->ruleGroupIds($locationId, $ruleId), $groupIds)]);
    }

    /**
     * @param iterable<string> $groupIds
     * @return array<string,mixed>|null
     */
    public function removeRuleGroups(string $locationId, string $ruleId, iterable $groupIds): ?array
    {
        return $this->updateAlertRule($locationId, $ruleId, ['group_ids' => Mappings::merge($this->ruleGroupIds($locationId, $ruleId), [], $groupIds)]);
    }

    /** @return array<string,mixed>|null the rule with exactly this name (list row) */
    public function findRule(string $locationId, string $name): ?array
    {
        foreach ($this->iterAlertRules($locationId) as $r) {
            if (($r['name'] ?? null) === $name) {
                return $r;
            }
        }
        return null;
    }

    /** @return array<string,mixed> */
    private function config(string $locationId): array
    {
        return Client::unwrap($this->getFirstAlertConfig($locationId)) ?? [];
    }

    /**
     * @param array<string,mixed> $cfg
     * @param list<array<string,mixed>> $mappings
     * @return array<string,mixed>|null
     */
    private function save(string $locationId, #[\SensitiveParameter] array $cfg, array $mappings): ?array
    {
        return $this->saveFirstAlertConfig($locationId, ['webhook_url' => $cfg['webhook_url'] ?? null, 'connector_mappings' => $mappings]);
    }

    /** @return list<string> */
    private function ruleGroupIds(string $locationId, string $ruleId): array
    {
        $rule = Client::unwrap($this->getAlertRule($locationId, $ruleId)) ?? [];
        return array_values(array_map(static fn ($g) => (string) $g['id'], $rule['groups'] ?? []));
    }
}
