<?php

namespace Brix\CRM\Type\Invoice;

use Lack\Invoice\Type\T_Invoice;

class T_CRM_Invoice extends T_Invoice
{

    /**
     * @var T_CRM_InvoiceItem[]
     */
    public array $items = [];

    /**
     * Lädt auch ältere Rechnungsvorlagen ohne Nummer, Datum oder Zahlungsziel.
     * Eindeutige Altformate werden in das neue Datumsformat überführt;
     * fehlende Werte werden nicht fachlich ergänzt.
     *
     * @param array $input Rechnungsdaten aus YAML.
     * @return array Normalisierte Daten für die Hydration.
     * @see T_Invoice
     * Beispiel: 2026-11-09 wird zu 09.11.2026, +7days zu +7 days.
     */
    public function __hydrate(array $input): array
    {
        $input['invoiceId'] ??= '';
        foreach (['invoiceDate', 'dueDate'] as $field) {
            $input[$field] ??= '';
            if (is_string($input[$field])
                && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $input[$field], $parts) === 1) {
                $input[$field] = $parts[3] . '.' . $parts[2] . '.' . $parts[1];
            }
        }
        if (is_string($input['dueDate'])
            && preg_match('/^\+(\d{1,4})(days?|weeks?)$/D', $input['dueDate'], $parts) === 1) {
            $input['dueDate'] = '+' . $parts[1] . ' ' . $parts[2];
        }

        return $input;
    }


    public function getTotalAmount(): float
    {
        $total = 0.0;
        foreach ($this->items as $item) {
            $total += $item->getTotalPrice();
        }
        return $total;
    }


}
