<?php

namespace Brix\CRM\Type\Overdue;

use Brix\CRM\Helper\CSVEntityTable;

class OverdueTable extends CSVEntityTable
{

    public function __construct(string $filePath)
    {
        parent::__construct(OverdueTableEntity::class, $filePath);
    }

    public function getEntryByInvoiceId(string $invoiceId): OverdueTableEntity
    {

        return $this->select(['invoiceId' => $invoiceId])
            ?? throw new \InvalidArgumentException("Overdue entry not found for invoiceId: $invoiceId");
    }

    /**
     * Vollständigen, ungefilterten Brix-Tax-Snapshot abgleichen.
     * Erst nach vollständiger Validierung speichern; Mahnhistorie bleibt erhalten.
     *
     * @param callable(string): ?array $resolveCustomer Liefert customerId und customerSlug oder null.
     * @return int Anzahl der offenen CRM-Rechnungen im Snapshot.
     */
    public function importOpenInvoices(string $file, callable $resolveCustomer, \DateTimeImmutable $today): int
    {
        $rows = $this->readOpenInvoices($file);
        $existing = [];
        foreach ($this->getData() as $entry) {
            if (isset($existing[$entry->invoiceId])) {
                throw new \InvalidArgumentException("Duplicate invoice {$entry->invoiceId} in CRM overdue table.");
            }
            $existing[$entry->invoiceId] = $entry;
        }

        // Fremde Rechnungen ignorieren, vorhandene Historie niemals löschen.
        $count = 0;
        foreach ($rows as $id => $row) {
            $customer = $resolveCustomer((string) $id);
            if ($customer === null) {
                if (isset($existing[$id])) {
                    $existing[$id]->overdueAmount = null;
                }
                continue;
            }
            $entry = $existing[$id] ?? new OverdueTableEntity();
            $entry->invoiceId = (string) $id;
            $entry->customerId = $customer['customerId'];
            $entry->customerSlug = $customer['customerSlug'];
            $entry->totalAmount = $row['total'];
            $entry->overdueAmount = $row['due'] < $today ? $row['open'] : 0.0;
            $entry->currency = 'EUR';
            $entry->invoiceDate = $row['date'];
            $entry->dueDate = $row['due']->format('Y-m-d');
            $entry->isPaid = false;
            if (($entry->reminderLevel ?? 0) === 0) {
                $entry->reminderLevel = in_array($entry->lastReminderDate, [null, '', '0000-00-00'], true)
                    ? 0 : 1;
            }
            if (!isset($existing[$id])) {
                $this->addObject($entry);
            }
            ++$count;
        }

        // Nicht mehr offene Rechnungen (auch Storno/Ausbuchung) nicht weiter mahnen.
        foreach ($existing as $id => $entry) {
            if (!isset($rows[$id])) {
                $entry->isPaid = true;
                $entry->overdueAmount = 0.0;
            }
        }

        $this->save();
        return $count;
    }

    private function readOpenInvoices(string $file): array
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new \InvalidArgumentException("Cannot read open invoices CSV '$file'.");
        }

        try {
            $header = fgetcsv($handle, escape: '');
            $required = [
                'Invoice Id', 'Recipient', 'Invoice Date', 'Due Date', 'Invoice Amount',
                'Amount Paid', 'Internal Amount', 'Amount Settled', 'Open', 'Days Overdue',
            ];
            if ($header === false || count($header) !== count(array_unique($header))
                || array_diff($required, $header) !== []) {
                throw new \InvalidArgumentException("Invalid open invoices CSV header in '$file'.");
            }

            $rows = [];
            $line = 1;
            while (($values = fgetcsv($handle, escape: '')) !== false) {
                ++$line;
                if ($values === [null]) {
                    continue;
                }
                if (count($values) !== count($header)) {
                    throw new \InvalidArgumentException("Invalid CSV column count in '$file' at line $line.");
                }
                $row = array_combine($header, $values);
                $id = (string) $row['Invoice Id'];
                if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D', $id) !== 1 || isset($rows[$id])) {
                    throw new \InvalidArgumentException("Invalid or duplicate invoice ID '$id' in '$file' at line $line.");
                }
                foreach (['Invoice Amount', 'Open'] as $column) {
                    if (preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $row[$column]) !== 1
                        || !is_finite((float) $row[$column]) || (float) $row[$column] <= 0) {
                        throw new \InvalidArgumentException("Invalid $column for invoice $id in '$file' at line $line.");
                    }
                }
                $date = OverdueTableEntity::parseDate((string) $row['Invoice Date']);
                $due = OverdueTableEntity::parseDate((string) $row['Due Date']);
                $rows[$id] = [
                    'date' => $date->format('Y-m-d'),
                    'due' => $due,
                    'total' => (float) $row['Invoice Amount'],
                    'open' => (float) $row['Open'],
                ];
            }
            if (!feof($handle)) {
                throw new \RuntimeException("Could not read complete open invoices CSV '$file'.");
            }
            return $rows;
        } finally {
            fclose($handle);
        }
    }
}
