<?php

declare(strict_types=1);

namespace IntelligenceCloud\Testing;

/**
 * Request-body rules of the published API (required fields, and the type, enum and format of each top-level
 * field) for FakeApi's strict mode. It was derived from openapi.yaml and is maintained by hand (there is no
 * generator for it): `tests/Unit/Testing/BodyRulesDriftTest.php` checks it against the SpecTables the SDK
 * itself uses, so a spec change that adds, removes or renames a body field fails that test.
 *
 * @internal
 */
final class BodyRules
{
    public const OPERATIONS = [
        'assignAlert' => [
            'required' => ['assignee_user_id', 'expected_assignee_user_id'],
            'fields' => [
                'assignee_user_id' => [
                    'type' => ['string', 'null'],
                    'format' => 'uuid',
                ],
                'expected_assignee_user_id' => [
                    'type' => ['string', 'null'],
                    'format' => 'uuid',
                ],
            ],
        ],
        'changeAlertStatus' => [
            'required' => ['status', 'expected_status', 'expected_assignee_user_id'],
            'fields' => [
                'status' => [
                    'type' => 'string',
                    'enum' => ['new', 'in_progress', 'escalated', 'resolved', 'dismissed'],
                ],
                'expected_status' => [
                    'type' => 'string',
                    'enum' => ['new', 'in_progress', 'escalated', 'resolved', 'dismissed'],
                ],
                'expected_assignee_user_id' => [
                    'type' => ['string', 'null'],
                    'format' => 'uuid',
                ],
                'assignee_user_id' => [
                    'type' => 'string',
                    'format' => 'uuid',
                ],
                'reason' => [
                    'type' => 'string',
                    'enum' => ['false_positive', 'duplicate_alert', 'not_relevant', 'other'],
                ],
                'note' => [
                    'type' => 'string',
                ],
            ],
        ],
        'login' => [
            'required' => ['email', 'password'],
            'fields' => [
                'email' => [
                    'type' => 'string',
                    'format' => 'email',
                ],
                'password' => [
                    'type' => 'string',
                    'format' => 'password',
                ],
            ],
        ],
        'refresh' => [
            'required' => ['refresh_token'],
            'fields' => [
                'refresh_token' => [
                    'type' => 'string',
                ],
            ],
        ],
        'updateResellerBranding' => [
            'required' => [],
            'fields' => [
                'display_name' => [
                    'type' => 'string',
                ],
                'primary_accent_color' => [
                    'type' => 'string',
                ],
                'secondary_accent_color' => [
                    'type' => 'string',
                ],
                'support_email' => [
                    'type' => 'string',
                    'format' => 'email',
                ],
                'support_portal_url' => [
                    'type' => 'string',
                    'format' => 'uri',
                ],
                'privacy_policy_url' => [
                    'type' => 'string',
                    'format' => 'uri',
                ],
                'terms_of_service_url' => [
                    'type' => 'string',
                    'format' => 'uri',
                ],
                'copyright_text' => [
                    'type' => 'string',
                ],
            ],
        ],
        'saveResellerSmtpSettings' => [
            'required' => ['sender_email', 'sender_name', 'smtp_host', 'smtp_port'],
            'fields' => [
                'smtp_host' => [
                    'type' => 'string',
                ],
                'smtp_port' => [
                    'type' => 'integer',
                ],
                'smtp_username' => [
                    'type' => 'string',
                ],
                'smtp_password' => [
                    'type' => 'string',
                    'format' => 'password',
                ],
                'sender_name' => [
                    'type' => 'string',
                ],
                'sender_email' => [
                    'type' => 'string',
                    'format' => 'email',
                ],
            ],
        ],
        'createCompany' => [
            'required' => ['company_name', 'primary_admin_contact_email', 'primary_admin_contact_name', 'primary_admin_contact_phone'],
            'fields' => [
                'company_name' => [
                    'type' => 'string',
                ],
                'company_code' => [
                    'type' => 'string',
                ],
                'primary_admin_contact_name' => [
                    'type' => 'string',
                ],
                'primary_admin_contact_email' => [
                    'type' => 'string',
                    'format' => 'email',
                ],
                'primary_admin_contact_phone' => [
                    'type' => 'string',
                ],
                'enabled_products' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'enum' => ['after-call-copilot', 'first-alert-copilot', 'insights-hub'],
                    ],
                ],
            ],
        ],
        'updateCompany' => [
            'required' => [],
            'fields' => [
                'company_name' => [
                    'type' => 'string',
                ],
                'company_code' => [
                    'type' => 'string',
                ],
                'primary_admin_contact_name' => [
                    'type' => 'string',
                ],
                'primary_admin_contact_email' => [
                    'type' => 'string',
                    'format' => 'email',
                ],
                'primary_admin_contact_phone' => [
                    'type' => 'string',
                ],
                'enabled_products' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'enum' => ['after-call-copilot', 'first-alert-copilot', 'insights-hub'],
                    ],
                ],
                'vertical' => [
                    'type' => 'string',
                ],
                'address' => [
                    'type' => 'string',
                ],
                'mfa_enforced' => [
                    'type' => 'boolean',
                ],
            ],
        ],
        'updateCompanyBranding' => [
            'required' => [],
            'fields' => [
                'display_name' => [
                    'type' => 'string',
                ],
                'primary_accent_color' => [
                    'type' => 'string',
                ],
                'secondary_accent_color' => [
                    'type' => 'string',
                ],
                'support_email' => [
                    'type' => 'string',
                    'format' => 'email',
                ],
                'privacy_policy_url' => [
                    'type' => 'string',
                    'format' => 'uri',
                ],
                'terms_of_service_url' => [
                    'type' => 'string',
                    'format' => 'uri',
                ],
                'copyright_text' => [
                    'type' => 'string',
                ],
            ],
        ],
        'claimCompanyDomain' => [
            'required' => ['domain'],
            'fields' => [
                'domain' => [
                    'type' => 'string',
                ],
            ],
        ],
        'connectIdentityProvider' => [
            'required' => ['acknowledgement', 'client_id', 'display_name', 'issuer', 'type', 'well_known_endpoint'],
            'fields' => [
                'type' => [
                    'type' => 'string',
                ],
                'display_name' => [
                    'type' => 'string',
                ],
                'issuer' => [
                    'type' => 'string',
                ],
                'well_known_endpoint' => [
                    'type' => 'string',
                    'format' => 'uri',
                ],
                'client_id' => [
                    'type' => 'string',
                ],
                'client_auth_method' => [
                    'type' => 'string',
                    'enum' => ['client_secret', 'none'],
                ],
                'client_secret' => [
                    'type' => 'string',
                    'format' => 'password',
                ],
                'secret_expires_at' => [
                    'type' => 'string',
                    'format' => 'date-time',
                ],
                'acknowledgement' => [
                    'type' => 'string',
                    'enum' => ['true', 'yes', 'acknowledged', '1'],
                ],
            ],
        ],
        'createLocation' => [
            'required' => ['city', 'country', 'location_name', 'state', 'street', 'vertical_id', 'zipcode'],
            'fields' => [
                'location_name' => [
                    'type' => 'string',
                ],
                'street' => [
                    'type' => 'string',
                ],
                'city' => [
                    'type' => 'string',
                ],
                'state' => [
                    'type' => 'string',
                ],
                'country' => [
                    'type' => 'string',
                ],
                'zipcode' => [
                    'type' => 'string',
                ],
                'vertical_id' => [
                    'type' => 'string',
                    'format' => 'uuid',
                ],
                'enabled_products' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'enum' => ['after-call-copilot', 'first-alert-copilot', 'insights-hub'],
                    ],
                ],
            ],
        ],
        'updateLocation' => [
            'required' => [],
            'fields' => [
                'location_name' => [
                    'type' => 'string',
                ],
                'street' => [
                    'type' => 'string',
                ],
                'city' => [
                    'type' => 'string',
                ],
                'state' => [
                    'type' => 'string',
                ],
                'country' => [
                    'type' => 'string',
                ],
                'zipcode' => [
                    'type' => 'string',
                ],
                'vertical_id' => [
                    'type' => 'string',
                    'format' => 'uuid',
                ],
                'enabled_products' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'enum' => ['after-call-copilot', 'first-alert-copilot', 'insights-hub'],
                    ],
                ],
            ],
        ],
        'createUserGroup' => [
            'required' => ['group_name'],
            'fields' => [
                'group_name' => [
                    'type' => 'string',
                ],
                'member_ids' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'format' => 'uuid',
                    ],
                ],
            ],
        ],
        'updateUserGroup' => [
            'required' => [],
            'fields' => [
                'group_name' => [
                    'type' => 'string',
                ],
                'member_ids' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'format' => 'uuid',
                    ],
                ],
            ],
        ],
        'setUserGroupMembership' => [
            'required' => ['group_ids'],
            'fields' => [
                'group_ids' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'format' => 'uuid',
                    ],
                ],
            ],
        ],
        'testConnector' => [
            'required' => ['config', 'type'],
            'fields' => [
                'type' => [
                    'type' => 'string',
                    'enum' => ['netsapiens'],
                ],
                'config' => [
                    'type' => 'object',
                ],
                'connector_id' => [
                    'type' => 'string',
                    'format' => 'uuid',
                ],
            ],
        ],
        'createConnector' => [
            'required' => ['config', 'name', 'type'],
            'fields' => [
                'name' => [
                    'type' => 'string',
                ],
                'type' => [
                    'type' => 'string',
                    'enum' => ['netsapiens'],
                ],
                'config' => [
                    'type' => 'object',
                ],
            ],
        ],
        'updateConnector' => [
            'required' => [],
            'fields' => [
                'name' => [
                    'type' => 'string',
                ],
                'config' => [
                    'type' => 'object',
                ],
            ],
        ],
        'createAlertRule' => [
            'required' => ['name', 'priority', 'triggers'],
            'fields' => [
                'name' => [
                    'type' => 'string',
                ],
                'priority' => [
                    'type' => 'string',
                    'enum' => ['critical', 'high', 'medium', 'low'],
                ],
                'match_logic' => [
                    'type' => 'string',
                    'enum' => ['any', 'all'],
                ],
                'enabled' => [
                    'type' => 'boolean',
                ],
                'triggers' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                    ],
                ],
                'group_ids' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'format' => 'uuid',
                    ],
                ],
            ],
        ],
        'updateAlertRule' => [
            'required' => [],
            'fields' => [
                'name' => [
                    'type' => 'string',
                ],
                'priority' => [
                    'type' => 'string',
                    'enum' => ['critical', 'high', 'medium', 'low'],
                ],
                'match_logic' => [
                    'type' => 'string',
                    'enum' => ['any', 'all'],
                ],
                'enabled' => [
                    'type' => 'boolean',
                ],
                'triggers' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                    ],
                ],
                'group_ids' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'format' => 'uuid',
                    ],
                ],
            ],
        ],
        'saveFirstAlertConfig' => [
            'required' => ['connector_mappings'],
            'fields' => [
                'webhook_url' => [
                    'type' => ['string', 'null'],
                    'format' => 'uri',
                ],
                'connector_mappings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                    ],
                ],
            ],
        ],
        'testFirstAlertWebhook' => [
            'required' => ['url'],
            'fields' => [
                'url' => [
                    'type' => 'string',
                    'format' => 'uri',
                ],
            ],
        ],
        'setAlertEmailPreferences' => [
            'required' => ['masterEnabled'],
            'fields' => [
                'masterEnabled' => [
                    'type' => 'boolean',
                ],
                'alerts' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                    ],
                ],
            ],
        ],
        'setAlertDigestPreferences' => [
            'required' => ['enabled', 'frequency', 'sendTime', 'timezone'],
            'fields' => [
                'enabled' => [
                    'type' => 'boolean',
                ],
                'frequency' => [
                    'type' => 'string',
                    'enum' => ['daily', 'weekly', 'both', 'never'],
                ],
                'sendTime' => [
                    'type' => 'string',
                ],
                'timezone' => [
                    'type' => 'string',
                ],
                'timeFormat' => [
                    'type' => 'string',
                    'enum' => ['12h', '24h'],
                ],
            ],
        ],
        'saveInsightsHubSetup' => [
            'required' => ['connector_mappings', 'group_access'],
            'fields' => [
                'connector_mappings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                    ],
                ],
                'group_access' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'format' => 'uuid',
                    ],
                ],
            ],
        ],
        'updateInsightsHubSetup' => [
            'required' => [],
            'fields' => [
                'connector_mappings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                    ],
                ],
                'group_access' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'format' => 'uuid',
                    ],
                ],
            ],
        ],
        'updateInsightsHubConfig' => [
            'required' => ['monitor_all_numbers'],
            'fields' => [
                'monitor_all_numbers' => [
                    'type' => 'boolean',
                ],
            ],
        ],
        'createCompanyUser' => [
            'required' => ['email', 'first_name', 'last_name', 'role'],
            'fields' => [
                'email' => [
                    'type' => 'string',
                    'format' => 'email',
                ],
                'first_name' => [
                    'type' => 'string',
                ],
                'last_name' => [
                    'type' => 'string',
                ],
                'phone_number' => [
                    'type' => 'string',
                ],
                'role' => [
                    'type' => 'string',
                    'enum' => ['customer_admin', 'frontline_user'],
                ],
                'location_ids' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'format' => 'uuid',
                    ],
                ],
                'send_invitation' => [
                    'type' => 'boolean',
                ],
                'auth_method' => [
                    'type' => 'string',
                    'enum' => ['password', 'sso'],
                ],
            ],
        ],
        'updateCompanyUser' => [
            'required' => [],
            'fields' => [
                'first_name' => [
                    'type' => 'string',
                ],
                'last_name' => [
                    'type' => 'string',
                ],
                'phone_number' => [
                    'type' => 'string',
                ],
                'department' => [
                    'type' => 'string',
                ],
                'role' => [
                    'type' => 'string',
                    'enum' => ['customer_admin', 'frontline_user'],
                ],
                'location_ids' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'format' => 'uuid',
                    ],
                ],
                'open_task_handoffs' => [
                    'type' => 'array',
                ],
            ],
        ],
        'setUserNumberMappings' => [
            'required' => ['mappings'],
            'fields' => [
                'mappings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                    ],
                ],
            ],
        ],
        'updateUserAfterCallSettings' => [
            'required' => [],
            'fields' => [
                'eoc_enabled' => [
                    'type' => 'boolean',
                ],
                'eod_enabled' => [
                    'type' => 'boolean',
                ],
                'eod_time' => [
                    'type' => 'string',
                ],
                'eod_timezone' => [
                    'type' => 'string',
                ],
                'digest_frequency' => [
                    'type' => 'string',
                    'enum' => ['daily', 'weekly', 'both', 'never'],
                ],
                'digest_time_format' => [
                    'type' => 'string',
                    'enum' => ['12h', '24h'],
                ],
                'connector_mappings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                    ],
                ],
            ],
        ],
        'saveAfterCallWebhook' => [
            'required' => ['webhook_url'],
            'fields' => [
                'webhook_url' => [
                    'type' => 'string',
                    'format' => 'uri',
                ],
                'enabled' => [
                    'type' => 'boolean',
                ],
            ],
        ],
        'createLocationWebhook' => [
            'required' => ['url', 'events'],
            'fields' => [
                'url' => [
                    'type' => 'string',
                    'format' => 'uri',
                ],
                'events' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'enum' => ['end_of_call_summary', 'first_alert_triggered'],
                    ],
                ],
                'enabled' => [
                    'type' => 'boolean',
                ],
                'receiver_drops_duplicates' => [
                    'type' => 'boolean',
                ],
            ],
        ],
        'updateWebhook' => [
            'required' => [],
            'fields' => [
                'url' => [
                    'type' => 'string',
                    'format' => 'uri',
                ],
                'events' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'enum' => ['end_of_call_summary', 'first_alert_triggered'],
                    ],
                ],
                'enabled' => [
                    'type' => 'boolean',
                ],
                'receiver_drops_duplicates' => [
                    'type' => 'boolean',
                ],
            ],
        ],
    ];
}
