<?php

declare(strict_types=1);

namespace Roster\App;

use Lyn\Db\Model;

final class Department extends Model
{
    protected static string $table = 'departments';
    protected static bool $timestamps = false;
    protected static array $fillable = ['code', 'name', 'color', 'min_daily_staff', 'weekly_budget'];
    protected static array $casts = [
        'id' => 'int',
        'min_daily_staff' => 'int',
        'weekly_budget' => 'float',
    ];
}

final class Employee extends Model
{
    protected static string $table = 'employees';
    protected static bool $timestamps = false;
    protected static array $fillable = [
        'department_id', 'name', 'email', 'password_hash', 'role',
        'title', 'hourly_rate', 'max_hours_week', 'skills', 'active',
    ];
    protected static array $hidden = ['password_hash'];
    protected static array $casts = [
        'id' => 'int',
        'department_id' => 'int',
        'hourly_rate' => 'float',
        'max_hours_week' => 'int',
        'active' => 'bool',
    ];
}

final class Shift extends Model
{
    protected static string $table = 'shifts';
    protected static bool $timestamps = false;
    protected static array $fillable = [
        'employee_id', 'department_id', 'work_date', 'start_time',
        'end_time', 'break_mins', 'shift_type', 'status', 'notes',
    ];
    protected static array $casts = [
        'id' => 'int',
        'department_id' => 'int',
        'break_mins' => 'int',
    ];
}

final class SwapRequest extends Model
{
    protected static string $table = 'swap_requests';
    protected static bool $timestamps = false;
    protected static array $fillable = [
        'shift_id', 'requester_id', 'target_employee_id', 'reason',
        'status', 'reviewed_by', 'created_at',
    ];
    protected static array $casts = [
        'id' => 'int',
        'shift_id' => 'int',
        'requester_id' => 'int',
        'created_at' => 'int',
    ];
}

final class TimeOff extends Model
{
    protected static string $table = 'time_off';
    protected static bool $timestamps = false;
    protected static array $fillable = [
        'employee_id', 'start_date', 'end_date', 'type',
        'reason', 'status', 'reviewed_by', 'created_at',
    ];
    protected static array $casts = [
        'id' => 'int',
        'employee_id' => 'int',
        'created_at' => 'int',
    ];
}

final class AuditLog extends Model
{
    protected static string $table = 'audit_logs';
    protected static bool $timestamps = false;
    protected static array $fillable = ['actor_name', 'action', 'summary', 'created_at'];
    protected static array $casts = [
        'id' => 'int',
        'created_at' => 'int',
    ];
}
