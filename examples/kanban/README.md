# SprintFlow — Zero-JS Advanced Project Management & Drag-and-Drop Kanban

A full-stack project management, sprint planning, and **HTML5 Drag-and-Drop Kanban** app built **100% in pure PHP (`.lyn`) and CSS** — **zero JavaScript files, zero `<script>` tags, zero `async`/`await`, zero Node.js**.

## Quick Start

```bash
./bin/lyn serve examples/kanban --port 8081
```

Open `http://127.0.0.1:8081` (auto-migrates SQLite and seeds 3 projects, 6 team members, 5 sprints, and 26 tasks).
Lyn Studio is available at `http://127.0.0.1:8081/_lyn/studio`.

## Capabilities Demonstrated

- **True Drag-and-Drop Kanban (Zero JS)**: `draggable="true"`, `onDragStart`, `onDragOver`, `onDrop`, and `onDragEnd` compiled directly from `.lyn` — move cards across columns OR drop onto any card to reorder vertically with atomic SQLite position re-indexing and live WIP limit alerts.
- **Browser History-Aware Multi-Facet Filters**: Priority, sprint, and assignee filters push shallow SPA history entries (`navigate($url, shallow: true)`) and restore smoothly on Back/Forward via `lyn:popstate`.
- **Multipart File Attachments with Live 0–100% Progress**: Task drawer uploads files via `call()`'s 6th slot `$progress` to `POST /api/tasks/{taskId}/attachments` (`UploadedFile` + `LocalDisk` / `S3Disk` storage).
- **Subtask Checklists & Live Discussion**: Interactive checklists and real-time comments synced across tabs via `live()`.
- **Sprints & Backlog Drag-and-Drop + Durable Queue Auto-Balancer**: Drag tasks between backlog and sprints, roll over unfinished tasks when completing a sprint, and dispatch `auto_balance_sprint` / `export_project_csv` background jobs with `JobProgressBar`.
- **Mailer & Scheduled Cron Tasks**: Queueable HTML workload digests via `Mailer::queue()` on `/team` and scheduled cron tasks via `Lyn\Schedule\Schedule` (`lyn schedule:list` / `lyn schedule:run`) on `/insights`.
