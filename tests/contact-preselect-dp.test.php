<?php
declare(strict_types=1);
// Contract: /contacts Send message preselects the tenant's own contact on
// /message; other-tenant/unknown ids fall back empty; DP shown from cache
// with initials fallback; /dashboard skeleton present + removed on settle.
function cp_assert(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: {$m}\n"); exit(1); } echo "PASS: {$m}\n"; }
$root = dirname(__DIR__);
$contacts = (string) file_get_contents($root . '/src/pages/dashboard/contacts.php');
$data = (string) file_get_contents($root . '/src/data/dashboard/message.data.php');
$message = (string) file_get_contents($root . '/src/pages/dashboard/message.php');
$overview = (string) file_get_contents($root . '/src/pages/dashboard/overview.php');
$css = (string) file_get_contents($root . '/public/assets/app.css');

cp_assert(str_contains($contacts, "page=message&contact_id=' . (int) \$contact['id']"), 'contacts Send message passes contact id');
cp_assert(str_contains($data, 'WHERE user_id = ? AND id = ?') || str_contains($data, "WHERE user_id = ? ORDER BY name ASC"), 'preselected contact resolved tenant-scoped');
cp_assert(str_contains($data, '$selectedContactId = 0;'), 'unknown/other-tenant id falls back to empty recipient');
cp_assert(!str_contains($data, "\$_GET['phone']"), 'raw phone from URL never trusted');
cp_assert(str_contains($message, 'aria-live="polite"') && str_contains($message, 'Clear selected recipient'), 'preselected recipient chip with change action');
cp_assert(str_contains($contacts, 'profile_picture_url') && str_contains($contacts, 'onerror="this.remove()"'), 'contacts DP from cache with initials fallback');
cp_assert(str_contains($contacts, 'loading="lazy"'), 'DP images lazy-loaded');
cp_assert(str_contains($overview, 'id="chartSkeleton"'), 'dashboard chart skeleton on load');
cp_assert(str_contains($overview, 'analyticsSkeleton') && str_contains($overview, "setAttribute('aria-busy', 'true')"), 'period switch shows skeleton with aria-busy');
cp_assert(str_contains($overview, 'finally') && str_contains($overview, "analyticsSkeleton?.classList.add('hidden')"), 'skeleton removed on success and error');
cp_assert(str_contains($css, 'prefers-reduced-motion') && str_contains($css, '.wg-skeleton::after{animation:none}'), 'skeleton respects reduced motion');
cp_assert(is_file($root . '/migrations/058_contact_profile_picture_cache.sql'), 'DP cache migration exists');
$messagePage = (string) file_get_contents($root . '/src/pages/dashboard/message.php');
$dashboardJs = (string) file_get_contents($root . '/public/assets/dashboard.js');
$index = (string) file_get_contents($root . '/public/index.php');
cp_assert(str_contains($messagePage, 'data-search-select'), 'shared search-select component used');
cp_assert(str_contains($messagePage, 'id="groupTypeahead"'), 'group field has search');
cp_assert(str_contains($dashboardJs, 'initSearchSelects') && str_contains($dashboardJs, 'ArrowDown'), 'keyboard-accessible search-select logic');
cp_assert(str_contains($dashboardJs, "apiUrl + '?limit=20&q='"), 'contact search server-side bounded');
cp_assert(!str_contains($messagePage, 'data-sub="<?= e($gJid) ?>"'), 'group search results do not show group id');
cp_assert(!str_contains($messagePage, '&middot; <?= e($gJid) ?>'), 'group dropdown does not show group id');
cp_assert(str_contains($messagePage, "'Unnamed group'"), 'unnamed group fallback without id');
cp_assert(str_contains($index, 'FROM whatsapp_groups WHERE user_id = ? AND group_jid = ?'), 'group send validated tenant-scoped');
cp_assert(str_contains($messagePage, 'id="addButtonBtn"'), 'composer has Add button builder');
cp_assert(str_contains($index, 'at most 3 buttons'), 'server enforces max 3 buttons');
cp_assert(str_contains($index, 'at most 20 characters'), 'server enforces button label length');
cp_assert(str_contains($index, 'Button IDs must be unique'), 'server enforces unique button ids');
cp_assert(str_contains($index, "'kind' => 'button'"), 'buttons reuse worker interactive payload');
cp_assert(str_contains($index, 'cannot be sent with attachments'), 'buttons+attachment combination rejected clearly');

cp_assert(str_contains($dashboardJs, "select.classList.add('hidden')") && str_contains($dashboardJs, "data-search-select-enhanced"), 'enhanced search-select hides underlying select (no duplicate recipient field)');
cp_assert(str_contains($dashboardJs, 'const syncInput') && str_contains($dashboardJs, 'select.value = option.value;'), 'chosen recipient synced to submitted select and shown in search field');
cp_assert(substr_count($messagePage, 'class="hidden w-full px-3 py-2 text-xs') === 2, 'search inputs hidden without JS, select remains no-JS fallback');
