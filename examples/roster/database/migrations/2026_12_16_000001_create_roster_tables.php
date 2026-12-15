<?php

declare(strict_types=1);

use Lyn\Db\Schema;
use Lyn\Db\Table;

return new class {
    public function up(): void
    {
        Schema::create('departments', function (Table $t): void {
            $t->id();
            $t->string('code')->unique();
            $t->string('name');
            $t->string('color')->default('#3b82f6');
            $t->integer('min_daily_staff')->default(2);
            $t->float('weekly_budget')->default(4500.0);
        });

        Schema::create('employees', function (Table $t): void {
            $t->id();
            $t->integer('department_id');
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password_hash');
            $t->string('role')->default('staff'); // 'manager' | 'lead' | 'staff'
            $t->string('title');
            $t->float('hourly_rate')->default(28.0);
            $t->integer('max_hours_week')->default(40);
            $t->string('skills')->default(''); // comma-separated certifications
            $t->integer('active')->default(1);
            $t->index('department_id');
        });

        Schema::create('shifts', function (Table $t): void {
            $t->id();
            $t->integer('employee_id')->nullable(); // null = open/unassigned shift
            $t->integer('department_id');
            $t->string('work_date'); // YYYY-MM-DD
            $t->string('start_time'); // HH:MM
            $t->string('end_time'); // HH:MM (may wrap past midnight for night shifts)
            $t->integer('break_mins')->default(30);
            $t->string('shift_type')->default('morning'); // 'morning' | 'afternoon' | 'night' | 'on_call'
            $t->string('status')->default('draft'); // 'draft' | 'published' | 'open' | 'completed'
            $t->string('notes')->default('');
            $t->index(['work_date', 'department_id']);
            $t->index(['employee_id', 'work_date']);
        });

        Schema::create('swap_requests', function (Table $t): void {
            $t->id();
            $t->integer('shift_id');
            $t->integer('requester_id');
            $t->integer('target_employee_id')->nullable(); // null = open marketplace swap
            $t->string('reason')->default('');
            $t->string('status')->default('pending'); // 'pending' | 'approved' | 'rejected'
            $t->string('reviewed_by')->nullable();
            $t->integer('created_at');
            $t->index(['status', 'created_at']);
        });

        Schema::create('time_off', function (Table $t): void {
            $t->id();
            $t->integer('employee_id');
            $t->string('start_date'); // YYYY-MM-DD
            $t->string('end_date'); // YYYY-MM-DD
            $t->string('type')->default('pto'); // 'pto' | 'sick' | 'unpaid'
            $t->string('reason')->default('');
            $t->string('status')->default('pending'); // 'pending' | 'approved' | 'rejected'
            $t->string('reviewed_by')->nullable();
            $t->integer('created_at');
            $t->index(['employee_id', 'status']);
        });

        Schema::create('audit_logs', function (Table $t): void {
            $t->id();
            $t->string('actor_name');
            $t->string('action');
            $t->string('summary');
            $t->integer('created_at');
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('time_off');
        Schema::dropIfExists('swap_requests');
        Schema::dropIfExists('shifts');
        Schema::dropIfExists('employees');
        Schema::dropIfExists('departments');
    }
};
