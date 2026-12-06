<?php

class CanonicalSchema
{
    public const ID_STRATEGY = 'internal int id primary key + public string *_id identifiers';

    public const TENANT_ID_COLUMN = 'tenant_id';
    public const USER_ID_COLUMN = 'user_id';
    public const MEMBER_ID_COLUMN = 'member_id';
    public const BRANCH_ID_COLUMN = 'branch_id';
    public const DEPARTMENT_ID_COLUMN = 'department_id';
    public const EVENT_ID_COLUMN = 'event_id';
    public const SESSION_ID_COLUMN = 'session_id';
    public const RECORD_ID_COLUMN = 'record_id';
    public const TRANSACTION_ID_COLUMN = 'transaction_id';
    public const ACCOUNT_ID_COLUMN = 'account_id';
    public const CATEGORY_ID_COLUMN = 'category_id';
    public const REQUEST_ID_COLUMN = 'request_id';
    public const PLAN_ID_COLUMN = 'plan_id';
    public const FLOW_ID_COLUMN = 'flow_id';
    public const SMS_MESSAGE_ID_COLUMN = 'sms_message_id';
    public const SMS_GATEWAY_ID_COLUMN = 'sms_gateway_id';

    public const TENANT_WIDE_TABLES = [
        'tenants',
        'users',
        'user_roles',
        'invitations',
        'branches',
        'departments',
        'events',
        'attendance_sessions',
        'finance_accounts',
        'fund_categories',
        'finances',
        'notifications',
        'flows',
        'sms_messages',
            'tenant_sms_gateways',
    ];

    public const BRANCH_SCOPED_TABLES = [
        'user_branches',
        'member_branches',
        'attendance_records',
        'event_registrations'
    ];

    public static function canonicalPrimaryKey(): string
    {
        return 'id';
    }

    public static function canonicalPublicIdColumn(string $entity): string
    {
        $map = [
            'tenant' => self::TENANT_ID_COLUMN,
            'user' => self::USER_ID_COLUMN,
            'sms_message' => self::SMS_MESSAGE_ID_COLUMN,
                'sms_gateway' => self::SMS_GATEWAY_ID_COLUMN,
            'member' => self::MEMBER_ID_COLUMN,
            'branch' => self::BRANCH_ID_COLUMN,
            'department' => self::DEPARTMENT_ID_COLUMN,
            'event' => self::EVENT_ID_COLUMN,
            'attendance_session' => self::SESSION_ID_COLUMN,
            'attendance_record' => self::RECORD_ID_COLUMN,
            'transaction' => self::TRANSACTION_ID_COLUMN,
            'account' => self::ACCOUNT_ID_COLUMN,
            'category' => self::CATEGORY_ID_COLUMN,
            'budget_request' => self::REQUEST_ID_COLUMN,
            'plan' => self::PLAN_ID_COLUMN,
            'flow' => self::FLOW_ID_COLUMN,
        ];

        if (!isset($map[$entity])) {
            throw new InvalidArgumentException('Unknown canonical entity: ' . $entity);
        }

        return $map[$entity];
    }

    public static function scopeForTable(string $table): string
    {
        if (in_array($table, self::BRANCH_SCOPED_TABLES, true)) {
            return 'branch';
        }

        if (in_array($table, self::TENANT_WIDE_TABLES, true)) {
            return 'tenant';
        }

        return 'shared';
    }
}
