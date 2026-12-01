<?php

namespace Brix\CRM\Type\Customer;

use DateTimeImmutable;
use InvalidArgumentException;
use Lack\Invoice\Type\T_Customer;

class T_CRM_Customer extends T_Customer
{
    public const REQUIRED_TEXT = ['customerId', 'customerSlug', 'tenant_id', 'name', 'street', 'zip', 'city', 'country'];


    /**
     * The Salutation of the Person in E-Mails (Like: "Sehr geehrte Frau Müller" or "Sehr geehrter Herr Müller") depending
     * on Sex and including Titles like (Dr.). Always starts with "Sehr geehrte" or "Sehr geehrter". If unclear
     * use "Sehr geehrte Damen und Herren".
     *
     * @var string
     */
    public string $salutation = "Sehr geehrte Damen und Herren";

    /**
     * @var string
     */
    public string $tenant_id = "";

    /**
     * The Phone Number
     *
     * @var string
     */
    public string $phone = "";

    /**
     * Mobile Phone Number
     *
     * @var string
     */
    public string $mobile = "";

    /**
     * The CC E-Mail Address
     *
     * @var string|null
     */
    public ?string $cc_email = null;

    /**
     * A short name for the customer (one word - short, lowercase)
     * Kürze Vornamen ab, z.B. "Hans-Peter Müller" -> "hp-mueller" or "Hans Müller" -> "h-mueller"
     * Uebersetze Umlaute!
     *
     * @var string
     */
    public string $customerSlug = "";

    /**
     * List of assets (domain, webspace, email etc.) belonging to this customer
     *
     * @var string[]
     */
    public array $assets = [];

    /**
     * Interne Kundenhinweise für die Rechnungserstellung, UTF-8-Klartext,
     * ggf. mehrzeilig. Standard leer. Nicht als Rechnungsanmerkung oder
     * XML-Inhalt übernehmen; die KI muss die Bedeutung für die konkrete
     * Rechnung mit dem Benutzer klären.
     * Beispiel: Hosting nicht erneut berechnen, Rücksprache mit Buchhaltung.
     *
     * @var string
     */
    public string $remarks = "";

    /**
     * Optionales Datum der wirksamen Beendigung des Kundenvertrags im
     * Format DD.MM.YYYY (z. B. 31.12.2026), einschließlich dieses Tages.
     * Standard null = kein bekanntes Kündigungsdatum. Nicht das Datum
     * der Kündigungserklärung. Auch bei einer Schlussrechnung oder
     * Rechnungsstellung für frühere Leistungen muss die KI bei einem
     * gesetzten Datum ausdrücklich rückfragen; keine automatische Sperre.
     *
     * @var string|null
     */
    public ?string $discontinuedBy = null;

    /**
     * Prüft die fachlich erforderlichen Kundendaten zentral.
     *
     * @param bool $newCustomer Bei Neuanlage ist die ID noch nicht vergeben,
     *                          dafür ist eine E-Mail-Adresse erforderlich.
     * @throws InvalidArgumentException Bei unvollständigen oder ungültigen Daten.
     * @see self::REQUIRED_TEXT
     * Beispiel: $customer->validate(true) vor der Vergabe einer Kundennummer.
     */
    public function validate(bool $newCustomer = false): void
    {
        $identifier = $this->customerId ?? $this->customerSlug;

        // Bei der Neuanlage wird die Kunden-ID erst nach der Prüfung vergeben.
        foreach (self::REQUIRED_TEXT as $field) {
            if ($newCustomer && $field === 'customerId') {
                continue;
            }
            if (trim((string) ($this->$field ?? '')) === '') {
                throw new InvalidArgumentException("Customer '$identifier': $field must be set.");
            }
        }
        if ($newCustomer && trim($this->email ?? '') === '') {
            throw new InvalidArgumentException("Customer '$identifier': email must be set.");
        }
        if ($this->country === 'DE' && preg_match('/^\d{5}$/D', $this->zip) !== 1) {
            throw new InvalidArgumentException("Customer '$identifier': zip must contain five digits for DE.");
        }

        // Ein bekanntes Vertragsende muss ein tatsächliches Datum sein.
        if ($this->discontinuedBy !== null) {
            $date = DateTimeImmutable::createFromFormat('!d.m.Y', $this->discontinuedBy);
            if ($date === false || $date->format('d.m.Y') !== $this->discontinuedBy) {
                throw new InvalidArgumentException(
                    "Customer '$identifier': discontinuedBy must be null or a valid DD.MM.YYYY date.",
                );
            }
        }
    }

    /**
     * Liefert die formatierte Anschrift für Anzeigen und Textkontexte.
     * Verwendet ausschließlich die strukturierten Felder, nicht address.
     *
     * @return string Mehrzeilige Anschrift inklusive Land.
     * @see self::validate()
     * Beispiel: $label = $customer->getAddressBlock().
     */
    public function getAddressBlock(): string
    {
        return implode("\n", array_filter([
            $this->name,
            $this->addressExtra,
            $this->street,
            $this->zip . ' ' . $this->city,
            $this->country,
        ], static fn (?string $part): bool => $part !== null && trim($part) !== ''));
    }

    /**
     * Liefert die zu speichernden Kundendaten ohne den abgeleiteten Adressblock.
     *
     * @return array<string, mixed> Kundendaten für customer.yml.
     * @see self::getAddressBlock()
     * Beispiel: $file->set_yaml($customer->toStorageData()).
     */
    public function toStorageData(): array
    {
        $data = get_object_vars($this);
        unset($data['address']);

        return $data;
    }
}
