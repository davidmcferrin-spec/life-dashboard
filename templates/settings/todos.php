<?php
/**
 * settings/todos.php — todo list tabs, sharing, dashboard pin
 *
 * @var array<string, mixed> $user
 */

$pageTitle = 'Todo lists';
$active    = 'todos';

$todoPrefs = new \Dashboard\Settings\PreferenceService(\Dashboard\DB\Database::getInstance());
$todoUserId = (int) $user['id'];
$todoDefaultList = (string) ($todoPrefs->get($todoUserId, \Dashboard\Settings\PreferenceService::KEY_TODO_WIDGET_LIST_ID, '') ?? '');
$todoStartView = (string) ($todoPrefs->get($todoUserId, 'todo_start_view', 'list') ?? 'list');
$todoShowOverdue = ($todoPrefs->get($todoUserId, 'todo_show_overdue_home', '1') ?? '1') !== '0';
$todoRemindMorning = ($todoPrefs->get($todoUserId, 'todo_remind_morning', '1') ?? '1') !== '0';
$todoLists = [];
try {
    $todoLists = \Dashboard\Todo\TodoService::fromDatabase(\Dashboard\DB\Database::getInstance())->listSummaries($todoUserId);
} catch (\Throwable) {
    $todoLists = [];
}
$settingsFormId = 'todo-display-form';

require __DIR__ . '/_shell-top.php';
?>

            <header class="mb-4">
                <?php $pageEyebrow = 'Settings'; $pageHeading = 'Todo lists'; require __DIR__ . '/../partials/page-heading.php'; ?>
                <p class="text-muted text-sm mt-1">
                    Manage list tabs, choose up to 4 for the dashboard widget, and share lists with other dashboard users.
                    Up to 10 lists per account.
                </p>
            </header>

            <form id="todo-display-form" method="post" action="/settings/todos/display" class="settings-block mb-6">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <h2 class="section-title mb-3">Display</h2>
                <label class="block mb-3">
                    <span class="mono text-xs text-faint">New todos go to</span>
                    <select name="default_list" class="input mt-1">
                        <?php foreach ($todoLists as $list): ?>
                        <option value="<?= e((string) $list['id']) ?>"<?= (string) $list['id'] === $todoDefaultList ? ' selected' : '' ?>><?= e((string) $list['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="block mb-3">
                    <span class="mono text-xs text-faint">Start in</span>
                    <select name="start_view" class="input mt-1">
                        <option value="list"<?= $todoStartView !== 'board' ? ' selected' : '' ?>>List view</option>
                        <option value="board"<?= $todoStartView === 'board' ? ' selected' : '' ?>>Board view</option>
                    </select>
                </label>
                <label class="flex items-center gap-2 mb-2">
                    <input type="checkbox" name="show_overdue_home" value="1"<?= $todoShowOverdue ? ' checked' : '' ?>>
                    Show overdue on Home
                </label>
                <label class="flex items-center gap-2">
                    <input type="checkbox" name="remind_morning" value="1"<?= $todoRemindMorning ? ' checked' : '' ?>>
                    Remind me at 8:00 AM
                </label>
            </form>


            <p class="mb-4">
                <button type="button" id="todo-list-add-open" class="btn-primary">Add list</button>
            </p>

            <div id="todo-list-add-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="todo-list-add-title">
                <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
                <div class="app-modal-panel surface">
                    <div class="flex items-center justify-between gap-2 mb-3">
                        <h2 id="todo-list-add-title" class="section-title text-sm">Add list</h2>
                        <button type="button" class="app-modal-close" data-lucide-x data-close aria-label="Close"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/x.svg'); ?></button>
                    </div>
                    <form id="todo-list-add-form" class="space-y-3">
                        <label class="block">
                            <span class="mono text-xs text-faint">Name</span>
                            <input type="text" name="name" required placeholder="Projects" maxlength="128" class="input w-full mt-1">
                        </label>
                        <p id="todo-list-add-error" class="ld-field-error hidden" role="alert"></p>
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" class="btn-primary">Add list</button>
                            <button type="button" class="btn" data-close>Cancel</button>
                        </div>
                    </form>
                </div>
            </div>

            <div id="todo-rename-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="todo-rename-title">
                <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
                <div class="app-modal-panel surface">
                    <div class="flex items-center justify-between gap-2 mb-3">
                        <h2 id="todo-rename-title" class="section-title text-sm">Rename list</h2>
                        <button type="button" class="app-modal-close" data-lucide-x data-close aria-label="Close"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/x.svg'); ?></button>
                    </div>
                    <form id="todo-rename-form" class="space-y-3">
                        <input type="hidden" id="todo-rename-id" name="list_id" value="">
                        <label class="block">
                            <span class="mono text-xs text-faint">Name</span>
                            <input type="text" id="todo-rename-input" name="name" maxlength="128" class="input mono text-xs w-full mt-1">
                        </label>
                        <p id="todo-rename-error" class="ld-field-error hidden" role="alert"></p>
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" class="btn-primary text-sm">Rename</button>
                            <button type="button" class="btn text-sm" data-close>Cancel</button>
                        </div>
                    </form>
                </div>
            </div>

            <div id="todo-manage-lists" class="space-y-3 mb-6">
                <p class="empty-state mono text-xs">Loading…</p>
            </div>

            <section id="todo-share-panel" class="settings-block hidden">
                <h2 class="section-title mb-1">Share list</h2>
                <p class="text-muted text-sm mb-3">
                    Sharing <span id="todo-share-list-name" class="text-secondary"></span> with another dashboard user.
                    <strong class="text-primary">Write</strong> can add and edit tasks;
                    <strong class="text-primary">Read</strong> can view and complete tasks assigned to them.
                </p>

                <form id="todo-share-form" class="flex flex-wrap gap-2 items-end mb-4">
                    <input type="hidden" id="todo-share-list-id" name="list_id" value="">
                    <label class="block flex-1 min-w-[10rem]">
                        <span class="mono text-xs text-faint">Username or email</span>
                        <input type="text" name="identifier" required class="input w-full mt-1" placeholder="colleague">
                    </label>
                    <label class="block">
                        <span class="mono text-xs text-faint">Permission</span>
                        <select name="permission" class="input mt-1">
                            <option value="write">Write</option>
                            <option value="read">Read</option>
                        </select>
                    </label>
                    <button type="submit" class="btn-primary">Share</button>
                </form>

                <ul id="todo-share-users" class="space-y-2 text-sm"></ul>
            </section>

            <p class="text-faint text-xs mono mt-4">
                Open the <a href="/todos" class="text-accent hover:underline">full todo page</a> to add tasks with notes and links.
            </p>

<?php
$settingsScripts = ['/assets/js/todos-manage.js?v=' . $assetVer];
require __DIR__ . '/_shell-bottom.php';
