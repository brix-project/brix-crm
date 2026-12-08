<?php

namespace Brix\CRM\Business;

use Brix\Core\Type\BrixEnv;
use Brix\CRM\Type\Overdue\OverdueTable;
use Brix\CRM\Type\Overdue\OverdueTableEntity;
use Brix\CRM\Type\T_CrmConfig;
use Brix\MailSpool\MailSpoolFacet;
use DateTimeImmutable;
use Lack\MailSpool\OutgoingMail;
use Lack\MailSpool\OutgoingMailAttachment;
use Phore\Cli\Output\Out;
use Phore\FileSystem\PhoreDirectory;

class OverdueManager
{
    public function __construct(
        public BrixEnv $brixEnv,
        public T_CrmConfig $config,
        public PhoreDirectory $customersDir,
    ) {
    }

    private function getOverDueTable(): OverdueTable
    {
        $file = $this->brixEnv->rootDir->withRelativePath($this->config->overdue_table)->assertFile(true);
        return new OverdueTable($file);
    }

    private function getCustomerManager(): CustomerManager
    {
        return new CustomerManager($this->brixEnv, $this->config, $this->customersDir);
    }

    public function importOpenInvoices(string $file): int
    {
        $table = $this->getOverDueTable();
        $customers = $this->getCustomerManager();

        return $table->importOpenInvoices($file, static function (string $invoiceId) use ($customers): ?array {
            try {
                $customer = $customers->getCustomerByInvoiceId($invoiceId)->customer;
            } catch (\InvalidArgumentException $error) {
                if ($error->getMessage() !== "No customer found for invoice id '$invoiceId'") {
                    throw $error;
                }
                Out::TextWarning("Skipping invoice $invoiceId: no matching CRM invoice.");
                return null;
            }

            return ['customerId' => $customer->customerId, 'customerSlug' => $customer->customerSlug];
        }, new DateTimeImmutable('today'));
    }

    public function listOverdueEntries(): array
    {
        $today = new DateTimeImmutable('today');
        $rows = [];
        $totalCents = 0;
        foreach ($this->getOverDueTable()->getData() as $entry) {
            if (!$entry->isOverdue($today)) {
                continue;
            }
            $rows[] = $entry;
            $totalCents += (int) round($entry->overdueAmount * 100);
        }

        return ['data' => $rows, 'total' => $totalCents / 100];
    }

    public function sendDueMail(string $invoiceId): void
    {
        $table = $this->getOverDueTable();
        $entry = $table->getEntryByInvoiceId($invoiceId);
        $today = new DateTimeImmutable('today');
        if (!$entry->isOverdue($today)) {
            throw new \InvalidArgumentException("Invoice $invoiceId: no imported overdue amount.");
        }

        $customerWrapper = $this->getCustomerManager()->getCustomerByInvoiceId($invoiceId);
        $customer = $customerWrapper->customer;
        $tenant = $this->config->getTenantById($customer->tenant_id);
        if ($tenant === null) {
            throw new \InvalidArgumentException("Invoice $invoiceId: unknown tenant {$customer->tenant_id}.");
        }
        $level = $entry->nextReminderLevel($today, $tenant->due_reminder_days_1);
        if ($level === null) {
            throw new \InvalidArgumentException("Invoice $invoiceId: reminder deadline not expired or final reminder already queued.");
        }

        // Die Daten der vorherigen Mahnung bleiben bis zum erfolgreichen Spooling erhalten.
        $days = $level === 1 ? $tenant->due_reminder_days_1 : $tenant->due_reminder_days_2;
        $deadline = $entry->calculateDeadline($today, $days);
        $template = $level === 1 ? $tenant->due_reminder_email_tpl : $tenant->due_reminder_email_tpl_2;
        $mailTemplate = $this->brixEnv->rootDir->withRelativePath($template)->assertFile();
        $mail = OutgoingMail::FromTemplate($mailTemplate, [
            'invoice' => (array) $entry,
            'customer' => (array) $customer,
            'amount' => number_format($entry->overdueAmount, 2, ',', '.'),
            'totalAmount' => number_format($entry->totalAmount, 2, ',', '.'),
            'overdueAmount' => number_format($entry->overdueAmount, 2, ',', '.'),
            'previousReminderDate' => $level === 2
                ? OverdueTableEntity::parseDate($entry->lastReminderDate)->format('d.m.Y') : '',
            'paymentDeadline' => $deadline->format('d.m.Y'),
            'reminderLevel' => $level,
        ]);

        // Empfänger und eindeutiger Betreff für die Eskalationsstufe prüfen.
        if (!filter_var($mail->headers['To'] ?? '', FILTER_VALIDATE_EMAIL)
            || strcasecmp($mail->headers['To'], (string) $customer->email) !== 0
            || trim((string) ($mail->headers['Subject'] ?? '')) === '') {
            throw new \InvalidArgumentException("Invoice $invoiceId: invalid recipient or subject in reminder template.");
        }
        $file = $customerWrapper->getInvoicePdfFile($invoiceId);
        $mail->attachments[] = new OutgoingMailAttachment($file->get_contents(), $file->getBasename());

        MailSpoolFacet::getInstance()->spoolMail($mail);
        $entry->recordReminder($level, $today, $days);
        $table->save();
    }

    public function buildDueMails(): void
    {
        foreach ($this->listOverdueEntries()['data'] as $entry) {
            try {
                $this->sendDueMail($entry->invoiceId);
                Out::TextSuccess("Due mail spooled for invoice {$entry->invoiceId}.");
            } catch (\InvalidArgumentException $error) {
                Out::TextWarning("Skipping invoice {$entry->invoiceId}: " . $error->getMessage());
            }
        }
    }
}
