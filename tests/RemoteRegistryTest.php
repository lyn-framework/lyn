<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\AppScaffold;
use Lyn\Dev\Profiler;
use Lyn\Dev\Studio;
use Lyn\Http\Request;
use Lyn\Project;
use Lyn\Ui\RemoteRegistry;
use RuntimeException;

final class RemoteRegistryTest
{
    public function run(): void
    {
        RemoteRegistry::reset();

        $badgeSrc = <<<'PHP'
<?php
namespace Remote\Ui;

function StatusBadge(string $label, string $tone = 'ok'): mixed
{
    return <span class={'badge ' . $tone}>{$label}</span>;
}
PHP;

        // 1. Discovery via registry.json
        RemoteRegistry::setFetcher(static function (string $url) use ($badgeSrc): array {
            if (str_ends_with($url, '/registry.json')) {
                return [
                    'status' => 200,
                    'body' => json_encode([
                        'components' => [
                            [
                                'name' => 'StatusBadge',
                                'version' => '1.1.0',
                                'category' => 'Feedback',
                                'author' => 'Jane Dev',
                                'website' => 'https://janedev.example',
                                'contributedAt' => '2026-12-10',
                                'description' => 'Compact status pill',
                                'tags' => ['badge', 'status'],
                                'file' => 'components/StatusBadge.lyn',
                            ],
                            [
                                'name' => 'UnsafeLink',
                                'author' => 'Mallory',
                                'website' => 'javascript:alert(1)',
                                'contributedAt' => '2026-12-09',
                                'file' => 'components/StatusBadge.lyn',
                            ],
                            [
                                'name' => 'Evil',
                                'file' => '../etc/passwd', // must be filtered out!
                            ],
                        ],
                    ]),
                ];
            }
            if (str_ends_with($url, '/components/StatusBadge.lyn')) {
                return ['status' => 200, 'body' => $badgeSrc];
            }
            if (str_ends_with($url, '/components/StatusBadgeDemo.lyn')) {
                return ['status' => 200, 'body' => "<?php\nnamespace Remote\\Demo;\nfunction Demo(): mixed { return <StatusBadge label=\"Online\" />; }\n"];
            }
            return ['status' => 404, 'body' => 'Not Found'];
        });

        $list = RemoteRegistry::list('lyn-framework/components', 'main');
        Assert::same('registry.json', $list['source'], 'discovered via registry.json');
        Assert::same(false, $list['empty'], 'not empty');
        Assert::same(2, count($list['items']), 'filtered out path-traversal entry');
        Assert::same('StatusBadge', $list['items'][0]['name'], 'parsed component name');
        Assert::same('Jane Dev', $list['items'][0]['author'], 'parsed contributor name');
        Assert::same('https://janedev.example', $list['items'][0]['website'], 'parsed contributor website');
        Assert::same('2026-12-10', $list['items'][0]['contributedAt'], 'parsed contribution date');
        Assert::same(null, $list['items'][1]['website'], 'rejected javascript: website URL');

        // 2. Preview & Install via Studio endpoints
        $dir = sys_get_temp_dir() . '/lyn_rem_reg_' . bin2hex(random_bytes(4));
        try {
            AppScaffold::createApp($dir);
            $project = Project::fromConfigFile($dir . '/lyn.json');
            $studio = new Studio($project, new Profiler($project->cacheDir()));

            $remResp = $studio->handle(new Request('GET', Studio::PREFIX . '/api/ui/remote', ['repo' => 'lyn-framework/components'], [], '', [], '127.0.0.1'));
            Assert::same(200, $remResp->status, 'Studio ui/remote 200');
            $remData = json_decode($remResp->body, true);
            Assert::same(2, count($remData['items']), 'Studio lists 2 remote components');
            Assert::same(false, $remData['items'][0]['installed'], 'not installed yet');

            $prevResp = $studio->handle(new Request('GET', Studio::PREFIX . '/api/ui/remote/preview', ['file' => 'components/StatusBadge.lyn'], [], '', [], '127.0.0.1'));
            Assert::same(200, $prevResp->status, 'Studio ui/remote/preview 200');
            Assert::contains('function StatusBadge', $prevResp->body, 'preview returns source');

            // Live interactive Demo rendering endpoint
            $demoResp = $studio->handle(new Request('GET', Studio::PREFIX . '/api/ui/remote/demo', [
                'file' => 'components/StatusBadge.lyn',
                'demo' => 'components/StatusBadgeDemo.lyn',
                'repo' => 'lyn-framework/components',
            ], [], '', [], '127.0.0.1'));
            Assert::same(200, $demoResp->status, 'Studio ui/remote/demo renders 200');
            Assert::same('SAMEORIGIN', $demoResp->headers['X-Frame-Options'] ?? null, 'demo iframe restricted to SAMEORIGIN');
            Assert::contains('Online', $demoResp->body, 'rendered live Demo component HTML');

            $instResp = $studio->handle(new Request('POST', Studio::PREFIX . '/api/ui/remote/install', [], [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
            ], json_encode(['file' => 'components/StatusBadge.lyn', 'repo' => 'lyn-framework/components']), [], '127.0.0.1'));
            Assert::same(200, $instResp->status, 'Studio ui/remote/install 200');
            $installedPath = $dir . '/ui/Components/StatusBadge.lyn';
            Assert::true(is_file($installedPath), 'StatusBadge.lyn installed');
            Assert::contains('namespace App\\Ui\\Components;', (string) file_get_contents($installedPath), 'namespace rewritten');
            Assert::same([], $project->check(), 'installed remote component passes lyn check');

            // 3. Fallback to GitHub git-tree grouping `components/<Name>/{component,demo,docs,faq}/`
            RemoteRegistry::setFetcher(static function (string $url): array {
                if (str_ends_with($url, '/registry.json')) {
                    return ['status' => 404, 'body' => ''];
                }
                if (str_contains($url, '/git/trees/')) {
                    return [
                        'status' => 200,
                        'body' => json_encode([
                            'tree' => [
                                ['type' => 'blob', 'path' => 'components/Overlay/Modal/component/Modal.lyn'],
                                ['type' => 'blob', 'path' => 'components/Overlay/Modal/demo/Demo.lyn'],
                                ['type' => 'blob', 'path' => 'components/Overlay/Modal/docs/README.md'],
                                ['type' => 'blob', 'path' => 'components/Overlay/Modal/faq/FAQ.md'],
                                ['type' => 'blob', 'path' => 'README.md'],
                            ],
                        ]),
                    ];
                }
                if (str_ends_with($url, '/components/Overlay/Modal/faq/FAQ.md')) {
                    return ['status' => 200, 'body' => '# Modal FAQ'];
                }
                return ['status' => 404, 'body' => ''];
            });
            $treeList = RemoteRegistry::list('lyn-framework/components', 'main', null, true);
            Assert::same('github-tree', $treeList['source'], 'fell back to github-tree');
            Assert::same(1, count($treeList['items']), 'grouped Modal component package into 1 entry');
            Assert::same('Modal', $treeList['items'][0]['name'], 'extracted Modal name');
            Assert::same('Overlay', $treeList['items'][0]['category'], 'extracted Overlay category');
            Assert::same(['Overlay'], $treeList['categories'], 'categories list returned');
            Assert::true(in_array('overlay', $treeList['tags'], true), 'tags include category tag');
            Assert::same('components/Overlay/Modal/component/Modal.lyn', $treeList['items'][0]['file'], 'component file linked');
            Assert::same('components/Overlay/Modal/demo/Demo.lyn', $treeList['items'][0]['demo'], 'demo file linked');
            Assert::same('components/Overlay/Modal/docs/README.md', $treeList['items'][0]['docs'], 'docs file linked');
            Assert::same('components/Overlay/Modal/faq/FAQ.md', $treeList['items'][0]['faq'], 'faq file linked');
            $faqPrev = RemoteRegistry::preview('components/Overlay/Modal/faq/FAQ.md');
            Assert::same('markdown', $faqPrev['kind'], 'FAQ preview identified as markdown');
            Assert::same('# Modal FAQ', $faqPrev['source'], 'FAQ markdown fetched');

            // 4. Graceful empty repository (404/409)
            RemoteRegistry::setFetcher(static fn (): array => ['status' => 404, 'body' => '{"message":"This repository is empty."}']);
            $emptyList = RemoteRegistry::list('lyn-framework/components', 'main', null, true);
            Assert::true($emptyList['empty'], 'empty repo handled gracefully');
            Assert::same([], $emptyList['items'], 'empty items list');

            // 5. Security: rejects invalid repo format
            $badRepo = false;
            try {
                RemoteRegistry::list('https://evil.com/x', 'main');
            } catch (RuntimeException) {
                $badRepo = true;
            }
            Assert::true($badRepo, 'rejects non-owner/repo format');
        } finally {
            self::rmDir($dir);
            RemoteRegistry::reset();
        }
    }

    private static function rmDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
