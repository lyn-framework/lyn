<?php

declare(strict_types=1);

namespace Kanban\App;

use Lyn\Db\Model;

final class User extends Model
{
    protected static string $table = 'users';
    protected static bool $timestamps = false;
    protected static array $hidden = ['password_hash'];
    protected static array $casts = [
        'id' => 'int',
        'capacity_pts' => 'int',
    ];
}

final class ProjectRecord extends Model
{
    protected static string $table = 'projects';
    protected static bool $timestamps = false;
    protected static array $casts = [
        'id' => 'int',
        'lead_id' => 'int',
        'next_seq' => 'int',
        'created_at' => 'int',
    ];
}

final class BoardColumn extends Model
{
    protected static string $table = 'columns';
    protected static bool $timestamps = false;
    protected static array $casts = [
        'id' => 'int',
        'project_id' => 'int',
        'wip_limit' => 'int',
        'position' => 'int',
        'is_done' => 'bool',
    ];
}

final class Sprint extends Model
{
    protected static string $table = 'sprints';
    protected static bool $timestamps = false;
    protected static array $casts = [
        'id' => 'int',
        'project_id' => 'int',
    ];
}

final class Task extends Model
{
    protected static string $table = 'tasks';
    protected static bool $timestamps = false;
    protected static array $casts = [
        'id' => 'int',
        'project_id' => 'int',
        'column_id' => 'int',
        'sprint_id' => 'int',
        'story_points' => 'int',
        'assignee_id' => 'int',
        'reporter_id' => 'int',
        'position' => 'int',
        'created_at' => 'int',
        'updated_at' => 'int',
    ];
}

final class Activity extends Model
{
    protected static string $table = 'activities';
    protected static bool $timestamps = false;
    protected static array $casts = [
        'id' => 'int',
        'project_id' => 'int',
        'task_id' => 'int',
        'created_at' => 'int',
    ];
}
