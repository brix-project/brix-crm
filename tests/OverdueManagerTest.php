<?php

declare(strict_types=1);

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 3) . '/autoload.php';

use Brix\CRM\Type\Overdue\OverdueTable;
use Brix\CRM\Type\Overdue\OverdueTableEntity;
use Brix\CRM\Type\T_CrmConfig_Tenant;
use Lack\MailSpool\OutgoingMail;

function checkOverdue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectInvalidOverdue(callable $fn): void
{
    try {
        $fn();
    } catch (InvalidArgumentException $error) {
        return;
    }
    throw new RuntimeException('Invalid overdue input accepted.');
}

$root = sys_get_temp_dir() . '/brix-overdue-' . bin2hex(random_bytes(8));
mkdir($root);
$statusFile = "$root/crm_overdue.csv";
$exportFile = "$root/open_invoices.csv";
$today = new DateTimeImmutable('2026-12-08');
$header = [
    'Invoice Id', 'Recipient', 'Invoice Date', 'Due Date', 'Invoice Amount',
    'Amount Paid', 'Internal Amount', 'Amount Settled', 'Open', 'Days Overdue',
];
$writeExport = static function (array $rows, array $columns = []) use ($exportFile, $header): void {
    $file = fopen($exportFile, 'wb');
    fputcsv($file, $columns ?: $header, escape: '');
    foreach ($rows as $row) {
        fputcsv($file, $row, escape: '');
    }
    fclose($file);
};
$resolve = static fn (string $id): ?array => $id === 'FOREIGN-1'
    ? null : ['customerId' => 'K1', 'customerSlug' => 'mock'];
$rows = [
    ['X-1', 'Muster GmbH', '2026-11-01', '2026-11-15', '1000.00', '650.00', '0', '650.00', '350.00', '23'],
    ['X-2', 'Muster GmbH', '2026-12-01', '2026-12-20', '100.00', '0', '0', '0', '100.00', '0'],
    ['X-4', 'Muster GmbH', '2026-10-01', '2026-10-15', '500.00', '100.00', '0', '100.00', '400.00', '54'],
    ['FOREIGN-1', 'Other', '2026-11-01', '2026-11-15', '20', '0', '0', '0', '20', '23'],
];

try {
    // Bestehende CSV ohne die neuen Felder: Datum der ersten Mahnung erhalten.
    file_put_contents($statusFile, "invoiceId,isPaid,reminderLevel,lastReminderDate\nX-3,n,1,2026-11-20\nX-4,n,,2026-11-20\n");
    $writeExport($rows);
    $table = new OverdueTable($statusFile);
    checkOverdue($table->importOpenInvoices($exportFile, $resolve, $today) === 3, 'Import count');
    $table = new OverdueTable($statusFile);
    $first = $table->getEntryByInvoiceId('X-1');
    $future = $table->getEntryByInvoiceId('X-2');
    $closed = $table->getEntryByInvoiceId('X-3');
    $legacy = $table->getEntryByInvoiceId('X-4');

    checkOverdue($first->totalAmount === 1000.0 && $first->overdueAmount === 350.0, 'Partial payment');
    checkOverdue($future->isPaid === false && !$future->isOverdue($today), 'Future invoice');
    checkOverdue($closed->isPaid === true && $closed->overdueAmount === 0.0
        && $closed->lastReminderDate === '2026-11-20', 'Closed invoice history');
    checkOverdue($legacy->reminderLevel === 1 && $legacy->nextReminderLevel($today, 14) === 2, 'Legacy reminder');
    expectInvalidOverdue(fn () => $table->getEntryByInvoiceId('FOREIGN-1'));

    $tenant = new T_CrmConfig_Tenant();
    checkOverdue($first->nextReminderLevel($today, $tenant->due_reminder_days_1) === 1, 'First reminder');
    $first->recordReminder(1, $today, $tenant->due_reminder_days_1);
    $table->save();

    // Wiederholter Import und Teilzahlung ändern weder Stufe noch Frist.
    $rows[0][5] = '900.00';
    $rows[0][7] = '900.00';
    $rows[0][8] = '100.00';
    $writeExport($rows);
    $table = new OverdueTable($statusFile);
    $table->importOpenInvoices($exportFile, $resolve, $today);
    $table = new OverdueTable($statusFile);
    $first = $table->getEntryByInvoiceId('X-1');
    checkOverdue(count($table->getData()) === 4 && $first->overdueAmount === 100.0
        && $first->reminderLevel === 1 && $first->reminderDueDate === '2026-12-22', 'Repeat import');
    checkOverdue($first->nextReminderLevel($today, 14) === null, 'Duplicate reminder on same day');
    checkOverdue($first->nextReminderLevel(new DateTimeImmutable('2026-12-22'), 14) === null, 'Deadline day');
    $secondDate = new DateTimeImmutable('2026-12-23');
    checkOverdue($first->nextReminderLevel($secondDate, 14) === 2, 'Second reminder after deadline');

    // Tatsächliches Template mit den Variablen aus OverdueManager rendern, ohne Spooling/SMTP.
    $mail = OutgoingMail::FromTemplate(dirname(__DIR__) . '/mock/tpl/due_email_2.txt', [
        'invoice' => (array) $first,
        'customer' => ['email' => 'billing@example.test', 'salutation' => 'Sehr geehrte Damen und Herren'],
        'amount' => number_format($first->overdueAmount, 2, ',', '.'),
        'previousReminderDate' => OverdueTableEntity::parseDate($first->lastReminderDate)->format('d.m.Y'),
        'paymentDeadline' => $first->calculateDeadline($secondDate, 7)->format('d.m.Y'),
    ]);
    checkOverdue($mail->headers['To'] === 'billing@example.test'
        && str_contains($mail->headers['Subject'], 'X-1')
        && str_contains($mail->textBody, '08.12.2026')
        && str_contains($mail->textBody, '100,00 EUR')
        && str_contains($mail->textBody, '30.12.2026')
        && str_contains($mail->textBody, 'gerichtliche Mahnverfahren')
        && !str_contains($mail->textBody, '{{'), 'Second reminder template');

    $first->recordReminder(2, $secondDate, 7);
    $table->save();
    $table = new OverdueTable($statusFile);
    $first = $table->getEntryByInvoiceId('X-1');
    checkOverdue($first->reminderLevel === 2 && $first->reminderDueDate === '2026-12-30'
        && $first->nextReminderLevel(new DateTimeImmutable('2027-01-02'), 14) === null, 'No third reminder');

    // Fehlerhafte Dateien dürfen die bestehende CSV nicht ändern.
    $before = hash_file('sha256', $statusFile);
    foreach ([
        [$rows[0], $rows[0]],
        [array_replace($rows[0], [8 => 'invalid'])],
        [array_replace($rows[0], [3 => '2026-02-31'])],
        [array_slice($rows[0], 0, 5)],
    ] as $invalidRows) {
        $writeExport($invalidRows);
        expectInvalidOverdue(fn () => (new OverdueTable($statusFile))->importOpenInvoices($exportFile, $resolve, $today));
        checkOverdue(hash_file('sha256', $statusFile) === $before, 'Invalid import wrote status');
    }
    $writeExport([], ['Invoice Id']);
    expectInvalidOverdue(fn () => (new OverdueTable($statusFile))->importOpenInvoices($exportFile, $resolve, $today));
    checkOverdue(hash_file('sha256', $statusFile) === $before, 'Invalid header wrote status');

    $writeExport([]);
    $table = new OverdueTable($statusFile);
    checkOverdue($table->importOpenInvoices($exportFile, $resolve, $today) === 0, 'Empty snapshot');
    $table = new OverdueTable($statusFile);
    foreach ($table->getData() as $entry) {
        checkOverdue($entry->isPaid === true && $entry->overdueAmount === 0.0
            && $entry->nextReminderLevel($today, 14) === null, 'Closed snapshot');
    }
    checkOverdue($table->getEntryByInvoiceId('X-1')->reminderLevel === 2, 'Closed history preserved');
    echo "OverdueManagerTest OK\n";
} finally {
    foreach ([$statusFile, $exportFile] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    rmdir($root);
}
