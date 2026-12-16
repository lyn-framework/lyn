<?php

declare(strict_types=1);

namespace Lyn;

use Attribute;
use Closure;
use InvalidArgumentException;

/**
 * Marks an HTTP endpoint (#[Route]), server function (RPC), or plain .lyn function for discovery
 * by the built-in `/_lyn/admin` console, with grouping and typed UI rendering.
 *
 *     #[Admin(group: 'Users', type: Admin::TABLE, title: 'All Users')]
 *     #[Route('/api/admin/users')]
 *     function list_admin_users(string $search = ''): array { ... }
 *
 *     #[Admin(
 *         group: 'Users',
 *         type: Admin::FORM,
 *         title: 'Create User',
 *         fields: ['role' => ['type' => 'select', 'options' => ['admin', 'member']]],
 *     )]
 *     #[Auth('admin')]
 *     function create_admin_user(string $name, string $email, string $role = 'member'): array { ... }
 *
 * Programmatic registration (for callables outside .lyn files) and group metadata:
 *
 *     Admin::group('Users', icon: 'users', order: 10, description: 'Manage accounts and roles');
 *     Admin::register('flush_cache', fn () => Cache::flush(), group: 'System', type: Admin::ACTION, danger: true);
 */
#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
final class Admin
{
    public const TABLE = 'table';
    public const STATS = 'stats';
    public const FORM = 'form';
    public const ACTION = 'action';
    public const LOG = 'log';
    public const DETAIL = 'detail';
    public const CHART = 'chart';
    public const IMPORT = 'import';
    public const CUSTOM = 'custom';

    /** @var list<string> */
    public const TYPES = [
        self::TABLE,
        self::STATS,
        self::FORM,
        self::ACTION,
        self::LOG,
        self::DETAIL,
        self::CHART,
        self::IMPORT,
        self::CUSTOM,
    ];

    /** @var array<string, array{name: string, icon: string, order: int, description: string}> */
    private static array $groups = [];

    /**
     * @var array<string, array{
     *     id: string,
     *     handler: Closure,
     *     meta: self,
     * }>
     */
    private static array $registered = [];

    public readonly string $group;
    public readonly string $type;

    /**
     * @param string $group Tab/group name in `/_lyn/admin`
     * @param string $type Renderer type: table, stats, form, action, log, detail, chart, import, custom
     * @param string|null $title Display title (defaults to humanized function name)
     * @param string $description Short explanation shown on the card
     * @param string $icon Optional SVG icon name (e.g. 'dashboard', 'users', 'tasks', 'settings', 'upload')
     * @param int $order Sort priority within its group (lower comes first)
     * @param int|null $groupOrder Optional sort priority for the group tab
     * @param string|null $ability Optional Auth::can($ability) gate required for this item
     * @param array<string, array<string, mixed>> $fields Per-parameter UI field definitions
     * @param list<string> $columns Preferred table column order for type: 'table'
     * @param string|null $confirm Confirmation prompt before running
     * @param bool $danger Highlights the run/submit button as destructive
     * @param bool|null $autoLoad Whether to load automatically on tab open (null = smart default by type)
     * @param string|null $submitLabel Custom submit button text
     * @param bool $hidden Exclude from `/_lyn/admin` even if auto-discovery matches
     */
    public function __construct(
        string $group = 'General',
        string $type = self::ACTION,
        public readonly ?string $title = null,
        public readonly string $description = '',
        public readonly string $icon = '',
        public readonly int $order = 100,
        public readonly ?int $groupOrder = null,
        public readonly ?string $ability = null,
        public readonly array $fields = [],
        public readonly array $columns = [],
        public readonly ?string $confirm = null,
        public readonly bool $danger = false,
        public readonly ?bool $autoLoad = null,
        public readonly ?string $submitLabel = null,
        public readonly bool $hidden = false,
    ) {
        $cleanGroup = trim($group);
        $this->group = $cleanGroup !== '' ? $cleanGroup : 'General';
        $normType = strtolower(trim($type));
        if (!in_array($normType, self::TYPES, true)) {
            throw new InvalidArgumentException(
                "Invalid #[Admin] type '{$type}'. Expected one of: " . implode(', ', self::TYPES),
            );
        }
        $this->type = $normType;
    }

    /** Configures display metadata (icon, tab order, description) for a group tab in `/_lyn/admin`. */
    public static function group(
        string $name,
        string $icon = '',
        int $order = 100,
        string $description = '',
    ): void {
        $clean = trim($name);
        if ($clean === '') {
            throw new InvalidArgumentException('Admin group name cannot be empty');
        }
        self::$groups[strtolower($clean)] = [
            'name' => $clean,
            'icon' => $icon,
            'order' => $order,
            'description' => $description,
        ];
    }

    /**
     * Programmatically registers any PHP callable/closure as an admin item in `/_lyn/admin`.
     *
     * @param array<string, array<string, mixed>> $fields
     * @param list<string> $columns
     */
    public static function register(
        string $id,
        callable $handler,
        string $group = 'General',
        string $type = self::ACTION,
        ?string $title = null,
        string $description = '',
        string $icon = '',
        int $order = 100,
        ?int $groupOrder = null,
        ?string $ability = null,
        array $fields = [],
        array $columns = [],
        ?string $confirm = null,
        bool $danger = false,
        ?bool $autoLoad = null,
        ?string $submitLabel = null,
    ): void {
        $cleanId = trim($id);
        if ($cleanId === '') {
            throw new InvalidArgumentException('Admin item id cannot be empty');
        }
        self::$registered[$cleanId] = [
            'id' => $cleanId,
            'handler' => Closure::fromCallable($handler),
            'meta' => new self(
                group: $group,
                type: $type,
                title: $title,
                description: $description,
                icon: $icon,
                order: $order,
                groupOrder: $groupOrder,
                ability: $ability,
                fields: $fields,
                columns: $columns,
                confirm: $confirm,
                danger: $danger,
                autoLoad: $autoLoad,
                submitLabel: $submitLabel,
            ),
        ];
    }

    /** @return array<string, array{name: string, icon: string, order: int, description: string}> */
    public static function groups(): array
    {
        return self::$groups;
    }

    /** @return array<string, array{id: string, handler: Closure, meta: self}> */
    public static function registered(): array
    {
        return self::$registered;
    }

    /** Clears programmatically registered groups and handlers (for tests). */
    public static function reset(): void
    {
        self::$groups = [];
        self::$registered = [];
    }

    /** Whether a given renderer type auto-loads by default when it has no required inputs. */
    public static function defaultAutoLoad(string $type): bool
    {
        return in_array($type, [self::TABLE, self::STATS, self::LOG, self::DETAIL, self::CHART], true);
    }
}
