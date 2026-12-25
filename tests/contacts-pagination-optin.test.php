<?php
declare(strict_types=1);
// Contacts: 10 per page + opt-in unchecked by default (explicit consent).
$fail = 0;
function check(bool $ok, string $msg): void { global $fail; echo ($ok ? "ok" : "FAIL") . " - $msg\n"; if (!$ok) $fail++; }
$data = file_get_contents(__DIR__ . '/../src/data/dashboard/contacts.data.php');
$view = file_get_contents(__DIR__ . '/../src/pages/dashboard/contacts.php');
$index = file_get_contents(__DIR__ . '/../public/index.php');
check(str_contains($data, '$contactsPerPage = 10;'), 'contacts page size is 10');
check(str_contains($view, 'Page <?= (int) $contactsPage ?> of <?= (int) $contactsTotalPages ?>'), 'page indicator present');
check(str_contains($view, 'Previous'), 'previous control present');
check(str_contains($view, 'Next'), 'next control present');
check(!preg_match('/name="opt_in" type="checkbox" checked/', $view), 'opt-in checkbox unchecked by default');
check(str_contains($view, 'agreed to receive messages'), 'opt-in label explains consent');
check(str_contains($index, "'opt_in' => isset(\$_POST['opt_in']) ? 1 : 0"), 'absent opt_in saves as 0, ticked saves as 1');
exit($fail ? 1 : 0);
