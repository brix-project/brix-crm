<?php

namespace Brix\CRM\Type\Overdue;

class OverdueTableEntity
{

    public string $invoiceId;

    public ?bool $isPaid = null;

    public ?string $customerId = null;

    public ?string $customerSlug = null;

    public ?float $totalAmount = null;

    /** Aktueller überfälliger Restbetrag aus dem vollständigen Tax-Export. */
    public ?float $overdueAmount = null;

    public ?string $currency = null;

    public ?string $invoiceDate = null;

    public ?string $dueDate = null;

    public ?int $reminderLevel = null;

    public ?string $lastReminderDate = "0000-00-00";

    public ?string $reminderDueDate = null;

    public static function parseDate(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value || $value === '0000-00-00') {
            throw new \InvalidArgumentException("Invalid ISO date '$value' in overdue data.");
        }
        return $date;
    }

    public function isOverdue(\DateTimeImmutable $today): bool
    {
        return $this->isPaid !== true && ($this->overdueAmount ?? 0) > 0
            && $this->dueDate !== null && self::parseDate($this->dueDate) < $today;
    }

    public function calculateDeadline(\DateTimeImmutable $today, int $days): \DateTimeImmutable
    {
        if ($days < 1) {
            throw new \InvalidArgumentException("Invoice {$this->invoiceId}: reminder deadline must be positive.");
        }
        return $today->modify("+$days days");
    }

    /** Legacy-Zeilen mit Mahndatum, aber ohne Stufe, als erste Mahnung behandeln. */
    public function nextReminderLevel(\DateTimeImmutable $today, int $firstDays): ?int
    {
        if (!$this->isOverdue($today)) {
            return null;
        }
        $level = $this->reminderLevel ?? 0;
        $hasDate = !in_array($this->lastReminderDate, [null, '', '0000-00-00'], true);
        if ($level === 0 && !$hasDate) {
            return 1;
        }
        if ($level >= 2) {
            return null;
        }
        if (!$hasDate || $level < 0) {
            throw new \InvalidArgumentException("Invoice {$this->invoiceId}: inconsistent reminder history.");
        }

        $previous = self::parseDate($this->lastReminderDate);
        $deadline = $this->reminderDueDate === null || $this->reminderDueDate === ''
            ? $this->calculateDeadline($previous, $firstDays)
            : self::parseDate($this->reminderDueDate);
        return $today > $deadline ? 2 : null;
    }

    /** Erst nach erfolgreichem Spooling aufrufen. */
    public function recordReminder(int $level, \DateTimeImmutable $today, int $days): void
    {
        $this->reminderDueDate = $this->calculateDeadline($today, $days)->format('Y-m-d');
        $this->reminderLevel = $level;
        $this->lastReminderDate = $today->format('Y-m-d');
    }
}
