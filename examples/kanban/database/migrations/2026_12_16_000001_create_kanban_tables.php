<?php

declare(strict_types=1);

use Lyn\Db\Schema;
use Lyn\Db\Table;

return new class {
    public function up(): void
    {
        Schema::create('users', function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password_hash');
            $t->string('role')->default('member'); // admin | lead | member
            $t->string('title');
            $t->string('avatar_color')->default('#6366f1');
            $t->integer('capacity_pts')->default(20);
        });

        Schema::create('projects', function (Table $t): void {
            $t->id();
            $t->string('code')->unique(); // e.g. SFL, API, MOB
            $t->string('name');
            $t->string('description')->default('');
            $t->string('color')->default('#6366f1');
            $t->integer('lead_id')->nullable();
            $t->integer('next_seq')->default(101);
            $t->integer('created_at');
        });

        Schema::create('columns', function (Table $t): void {
            $t->id();
            $t->integer('project_id');
            $t->string('slug');
            $t->string('name');
            $t->string('color')->default('#64748b');
            $t->integer('wip_limit')->default(0); // 0 = unlimited
            $t->integer('position')->default(0);
            $t->integer('is_done')->default(0);
            $t->index(['project_id', 'position']);
        });

        Schema::create('sprints', function (Table $t): void {
            $t->id();
            $t->integer('project_id');
            $t->string('name');
            $t->string('goal')->default('');
            $t->string('start_date');
            $t->string('end_date');
            $t->string('status')->default('planned'); // active | planned | completed
            $t->index(['project_id', 'status']);
        });

        Schema::create('tasks', function (Table $t): void {
            $t->id();
            $t->integer('project_id');
            $t->integer('column_id');
            $t->integer('sprint_id')->nullable();
            $t->string('code')->unique();
            $t->string('title');
            $t->text('description')->default('');
            $t->string('priority')->default('medium'); // urgent | high | medium | low
            $t->string('type')->default('feature'); // feature | bug | chore | spike
            $t->integer('story_points')->default(3);
            $t->integer('assignee_id')->nullable();
            $t->integer('reporter_id')->nullable();
            $t->string('due_date')->nullable();
            $t->string('labels')->default('');
            $t->integer('position')->default(0);
            $t->text('checklist_json')->default('[]');
            $t->integer('created_at');
            $t->integer('updated_at');
            $t->index(['project_id', 'column_id', 'position']);
            $t->index(['sprint_id']);
            $t->index(['assignee_id']);
        });

        Schema::create('task_comments', function (Table $t): void {
            $t->id();
            $t->integer('task_id');
            $t->integer('user_id');
            $t->text('body');
            $t->integer('created_at');
            $t->index(['task_id', 'created_at']);
        });

        Schema::create('task_attachments', function (Table $t): void {
            $t->id();
            $t->integer('task_id');
            $t->integer('user_id');
            $t->string('file_name');
            $t->string('storage_path');
            $t->string('mime_type');
            $t->integer('size_bytes')->default(0);
            $t->integer('created_at');
            $t->index(['task_id']);
        });

        Schema::create('activities', function (Table $t): void {
            $t->id();
            $t->integer('project_id');
            $t->integer('task_id')->nullable();
            $t->string('actor_name');
            $t->string('action');
            $t->string('summary');
            $t->integer('created_at');
            $t->index(['project_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activities');
        Schema::dropIfExists('task_attachments');
        Schema::dropIfExists('task_comments');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('sprints');
        Schema::dropIfExists('columns');
        Schema::dropIfExists('projects');
        Schema::dropIfExists('users');
    }
};
