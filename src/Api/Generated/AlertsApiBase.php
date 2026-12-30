<?php

declare(strict_types=1);

namespace IntelligenceCloud\Api\Generated;

use IntelligenceCloud\Client;
use IntelligenceCloud\Page;

/** Alerts operations, generated from openapi.yaml. Do not edit by hand. */
class AlertsApiBase
{
    public function __construct(protected readonly Client $c)
    {
    }

    /** List alerts. `GET /alerts` */
    public function listAlerts(array $filters = []): Page
    {
        return $this->c->page('listAlerts', [], $filters);
    }

    /** Every row of listAlerts(), following cursors 100 at a time. @return \Generator<int, array<string,mixed>> */
    public function iterAlerts(array $filters = []): \Generator
    {
        return $this->c->iterate('listAlerts', [], $filters);
    }

    /** Alert totals. `GET /alerts/dashboard` @return array<string,mixed>|null */
    public function getAlertsDashboard(array $filters = []): ?array
    {
        return $this->c->call('getAlertsDashboard', [], $filters, null);
    }

    /** List who holds alerts. `GET /alerts/assignees` @return array<string,mixed>|null */
    public function listAlertHolders(array $filters = []): ?array
    {
        return $this->c->call('listAlertHolders', [], $filters, null);
    }

    /** Assign an alert. `PATCH /alerts/{alertId}` @return array<string,mixed>|null */
    public function assignAlert(string $alertId, array $body): ?array
    {
        return $this->c->call('assignAlert', ['alertId' => $alertId], [], $body);
    }

    /** List who an alert can be assigned to. `GET /alerts/{alertId}/assignees` */
    public function listAlertAssignees(string $alertId, array $filters = []): Page
    {
        return $this->c->page('listAlertAssignees', ['alertId' => $alertId], $filters);
    }

    /** Every row of listAlertAssignees(), following cursors 100 at a time. @return \Generator<int, array<string,mixed>> */
    public function iterAlertAssignees(string $alertId, array $filters = []): \Generator
    {
        return $this->c->iterate('listAlertAssignees', ['alertId' => $alertId], $filters);
    }

    /** List an alert's status changes. `GET /alerts/{alertId}/status-changes` */
    public function listAlertStatusChanges(string $alertId, array $filters = []): Page
    {
        return $this->c->page('listAlertStatusChanges', ['alertId' => $alertId], $filters);
    }

    /** Every row of listAlertStatusChanges(), following cursors 100 at a time. @return \Generator<int, array<string,mixed>> */
    public function iterAlertStatusChanges(string $alertId, array $filters = []): \Generator
    {
        return $this->c->iterate('listAlertStatusChanges', ['alertId' => $alertId], $filters);
    }

    /** Change an alert's status. `POST /alerts/{alertId}/status-changes` @return array<string,mixed>|null */
    public function changeAlertStatus(string $alertId, array $body): ?array
    {
        return $this->c->call('changeAlertStatus', ['alertId' => $alertId], [], $body);
    }

    /** Read a status change. `GET /alerts/{alertId}/status-changes/{changeId}` @return array<string,mixed>|null */
    public function getAlertStatusChange(string $alertId, string $changeId): ?array
    {
        return $this->c->call('getAlertStatusChange', ['alertId' => $alertId, 'changeId' => $changeId], [], null);
    }

    /** Read an alert's activity. `GET /alerts/{alertId}/activity` */
    public function listAlertActivity(string $alertId, array $filters = []): Page
    {
        return $this->c->page('listAlertActivity', ['alertId' => $alertId], $filters);
    }

    /** Every row of listAlertActivity(), following cursors 100 at a time. @return \Generator<int, array<string,mixed>> */
    public function iterAlertActivity(string $alertId, array $filters = []): \Generator
    {
        return $this->c->iterate('listAlertActivity', ['alertId' => $alertId], $filters);
    }
}
