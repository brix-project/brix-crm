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
     * Erlaubt das Laden alter CRM-Kunden, ohne fehlende Rechnungsanschriften
     * aus dem Freitext zu erraten. Für neue Kunden und beim Rechnungsbau
     * bleiben die strukturierten Pflichtfelder verbindlich.
     *
     * @param array $input Unveränderte Kundenstammdaten aus YAML.
     * @return array Daten mit leeren Platzhaltern für fehlende Pflichtfelder.
     * @see T_Customer
     * Beispiel: Ein alter Kunde ohne zip erhält zip = '' bis zur Migration.
     */
    public function __hydrate(array $input): array
    {
        foreach (['name', 'street', 'zip', 'city'] as $field) {
            $input[$field] ??= '';
        }

        // Historisch war eine leere E-Mail zulässig; die neue API verwendet null.
        if (($input['email'] ?? null) === '') {
            $input['email'] = null;
        }
        if (($input['vatNumber'] ?? null) === '') {
            $input['vatNumber'] = null;
        }

        return $input;
    }
}
