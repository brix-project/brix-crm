<?php

namespace Brix\CRM\Type\Customer;

use Lack\Invoice\Type\T_Customer;

class T_CRM_Customer extends T_Customer
{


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
}
