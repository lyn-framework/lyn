# Contributing to Lyn Components

Community UI components live in the official [**lyn-framework/components**](https://github.com/lyn-framework/components) repository and are automatically discoverable inside **Lyn Studio** (`/_lyn/studio` → **UI & Generator → Online Explorer**) and on [lynphp.com/components](https://lynphp.com/components).

---

## 1. Repository Directory Layout

Every component lives in its own folder grouped by **Category** and **ComponentName**, with separate folders for source, live demo, documentation, FAQ, and preview image:

```text
lyn-framework/components/
├── registry.json
└── components/
    └── <Category>/
        └── <ComponentName>/
            ├── component/
            │   └── <ComponentName>.lyn    # Main component source (required)
            ├── demo/
            │   └── Demo.lyn               # Live interactive demo rendered in Studio
            ├── docs/
            │   └── README.md              # Props, usage examples, notes (Markdown)
            ├── faq/
            │   └── FAQ.md                 # Common questions & troubleshooting (Markdown)
            └── preview/
                └── preview.svg            # 16:9 quick-glance preview (svg, png, jpg, webp)
```

Common categories: `Data`, `Navigation`, `CRUD`, `Forms`, `Feedback`, `Overlay`, `Layout`, `Charts`.

---

## 2. Registering Your Component in `registry.json`

Add an entry to the `components` array in root `registry.json`:

```json
{
    "name": "StatusBadge",
    "version": "1.0.0",
    "category": "Feedback",
    "author": "Your Name",
    "website": "https://yoursite.example",
    "contributedAt": "2026-12-11",
    "description": "Compact status pill with semantic tone presets and optional dot indicator.",
    "tags": ["badge", "status", "pill", "feedback"],
    "file": "components/Feedback/StatusBadge/component/StatusBadge.lyn",
    "demo": "components/Feedback/StatusBadge/demo/Demo.lyn",
    "docs": "components/Feedback/StatusBadge/docs/README.md",
    "faq": "components/Feedback/StatusBadge/faq/FAQ.md",
    "image": "components/Feedback/StatusBadge/preview/preview.svg"
}
```

### Field Reference

| Field | Required | Description |
| --- | --- | --- |
| `name` | Yes | PascalCase component function name (must match `<ComponentName>.lyn`). |
| `version` | Yes | SemVer string (e.g. `1.0.0`). |
| `category` | Yes | Top-level category folder name (`Data`, `Forms`, `Feedback`, etc.). |
| `author` | Recommended | Contributor display name shown on the card and inspector header. |
| `website` | Optional | Contributor URL (`http://` or `https://` only; other schemes are rejected). |
| `contributedAt` | Recommended | Contribution date in `YYYY-MM-DD` format. |
| `description` | Yes | Short 1-sentence summary shown on the explorer card. |
| `tags` | Recommended | Lowercase search/filter tags. |
| `file` | Yes | Relative path to the `.lyn` component file (no `..` traversal). |
| `demo` | Recommended | Relative path to `demo/Demo.lyn` for live interactive rendering in Studio. |
| `docs` | Recommended | Relative path to `docs/README.md`. |
| `faq` | Optional | Relative path to `faq/FAQ.md`. |
| `image` | Recommended | Relative path to `preview/preview.svg` (or `.png` / `.jpg` / `.webp`, 16:9 aspect ratio). |

---

## 3. Writing Component & Demo Files

### Component (`component/<Name>.lyn`)
- Keep components **self-contained** with zero external Composer or npm dependencies.
- Declare a namespace (Lyn Studio automatically rewrites it to the user's `App\Ui\Components` namespace on install).
- Use typed PHP 8.2+ parameters with sensible defaults.

```php
<?php

namespace Lyn\Components\Feedback;

function StatusBadge(string $label, string $tone = 'ok'): mixed
{
    $colors = [
        'ok' => 'background:#dcfce7;color:#166534',
        'warn' => 'background:#fef3c7;color:#92400e',
        'err' => 'background:#ffe4e6;color:#9f1239',
    ];
    $style = 'display:inline-flex;align-items:center;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:600;' . ($colors[$tone] ?? $colors['ok']);

    return <span style={$style}>{$label}</span>;
}
```

### Live Demo (`demo/Demo.lyn`)
Lyn Studio compiles your component alongside `demo/Demo.lyn` in an isolated sandbox and renders `<Demo />` live inside an iframe:
- Export a zero-argument `function Demo(): mixed` component.
- Use realistic sample data (no database connection required).

```php
<?php

namespace Lyn\Components\Feedback;

function Demo(): mixed
{
    return (
        <div style="display:flex;gap:10px;padding:24px;font-family:system-ui,sans-serif">
            <StatusBadge label="Operational" tone="ok" />
            <StatusBadge label="Degraded" tone="warn" />
            <StatusBadge label="Outage" tone="err" />
        </div>
    );
}
```

---

## 4. Testing Your Component in Lyn Studio Before Opening a PR

1. Fork [**lyn-framework/components**](https://github.com/lyn-framework/components) and push your branch.
2. Start any local Lyn app with Studio enabled:
   ```bash
   php bin/lyn serve path/to/your-app
   ```
3. Open `http://127.0.0.1:8080/_lyn/studio` → **UI & Generator → Online Explorer**.
4. Enter `your-github-username/components` (and your branch name) in the repository box and click **Load**.
5. Verify:
   - Your preview card renders cleanly with image, category, tags, and contributor attribution.
   - **Demo** tab renders `<Demo />` interactively with zero errors.
   - **Docs** and **FAQ** tabs render clean Markdown.
   - Clicking **Install** installs the component and `php bin/lyn check` passes with 0 errors.

---

## 5. Pull Request Checklist

- [ ] Component lives under `components/<Category>/<ComponentName>/{component,demo,docs,faq,preview}/`
- [ ] Entry added to `registry.json` with valid `author`, `website` (`https://`), and `contributedAt` (`YYYY-MM-DD`)
- [ ] Validated locally with `lyn check` and tested via Lyn Studio Online Explorer
- [ ] Zero external dependencies and no hardcoded secrets or absolute paths
