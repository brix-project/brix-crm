# Brix CRM

## Rechnungen mit lack/invoice

Brix CRM benötigt PHP 8.5 oder neuer und verwendet `lack/invoice:dev-main`.
Nach einem Update muss die neue Bibliotheksversion installiert werden.
Die vorhandene Kickstart-Konfiguration nutzt den PHP-Flavor `unstable`
(Ubuntu 26.04, PHP 8.5). Composer benötigt unter anderem DOM/libxml und
mbstring für den Rechnungsrenderer.

Endgültige Rechnungen werden über den bestehenden Invoice-Build-Befehl
als ZUGFeRD-Hybrid-PDF (EN 16931) erzeugt. Dateiname, Export und der
bestehende Mailspool-Ablauf bleiben gleich. Die Entwurfsvorschau in
`.cur-invoice/invoice.pdf` ist weiterhin ein gewöhnliches PDF mit
der temporären Nummer ENTWURF; im YAML bleibt die Nummer leer.
Angebote werden weiterhin ausschließlich als PDF erzeugt.

### Bestehende Stammdaten vorbereiten

Vor der ersten Rechnungserzeugung die echten Stammdaten ergänzen:

- In jeder Tenant-Layoutdatei: `sellerName`, `sellerStreet`, `sellerZip`,
  `sellerCity`, `sellerCountry` (DE), mindestens `sellerVatNumber` oder
  `sellerTaxNumber` und für Überweisungen `iban`. Optional `bic`,
  `bankAccountHolder`, `sellerContact`, `sellerPhone`, `sellerEmail`.
- In jeder `customer.yml`: `name`, `street`, `zip` (als String),
  `city`, `country` (DE); optional `addressExtra`, `vatNumber`,
  `buyerReference`. Der bisherige Freitext `address` bleibt für
  bestehende Mailvorlagen erhalten. Er ersetzt keine strukturierten Daten.
- In Rechnung und Rechnungsvorlage: gültiges Zahlungsziel
  (`dueDate: "+7 days"` oder ein tatsächliches Datum im Format
  DD.MM.YYYY), mindestens eine Position mit Nettopreis und Menge.
  Die Zahlungsart muss zu `paymentMeansCode` passen (58 = SEPA,
  30 = Überweisung, 10 = bar). Nur tatsächlich vereinbarte Daten verwenden.
- Leere Nummern und Ausstellungsdaten in Vorlagen sind zulässig; das CRM
  vergibt diese beim Erstellen. Beim Laden werden eindeutige alte
  Datumsformate YYYY-MM-DD und relative Ziele wie +7days normalisiert.
  Fehlende Anschriften oder Zahlungsziele in Altdateien werden nicht
  automatisch aus Freitext oder durch erfundene Werte ersetzt.

Alle Pflichtfelder, Formate und Standardwerte sind in den PHPDocs der
[Rechnungstypen](https://github.com/lack-project/lack-invoice/tree/main/src/Type)
beschrieben. Nicht unterstützte Geschäftsvorfälle wie Reverse Charge
oder steuerbefreite Leistungen dürfen nicht als regulär steuerpflichtige
Rechnungen umgedeutet werden.

### Leistungszeiträume und Fonts

In Positionen oder auf Rechnungsebene entweder `deliveryDate`
(DD.MM.YYYY oder MM.YYYY) oder `periodStart` und `periodEnd` setzen.
Positionswerte überschreiben die Rechnungswerte; ohne explizite Angaben
verwendet die Library den vorherigen Kalendermonat. Bei Folgerechnungen
den tatsächlichen Zeitraum prüfen. `unitCode` beschreibt die Einheit,
beispielsweise LS für Pauschale, HUR für Stunde oder MON für Monat.

Eigene lokale statische TTF-Dateien werden in derselben Tenant-Layoutdatei
über `fontRegular` und `fontBold` sowie optional `fontItalic` und
`fontBoldItalic` konfiguriert. Ohne diese Felder gilt DejaVu Sans.
Relative Logo- und Font-Pfade beziehen sich auf das Arbeitsverzeichnis.
Schriften müssen für die Einbettung lizenziert sein.

### Demo und Prüfung

Die YAML-Dateien unter `mock/` enthalten ausschließlich Beispieldaten.
Aus dem Mock-Arbeitsverzeichnis kann die vorhandene Rechnung X-4 des
Kunden K2 neu gebaut werden; die vorhandene alte PDF-Datei ist kein
Nachweis für ZUGFeRD. Für Entwürfe bestehender Mock-Kunden muss die
Tenant-Vorlage `mock/tpl/leuffen/invoice-tpl.yml` als `invoice-tpl.yml`
in deren Kundenverzeichnis liegen. Keine echten Mails aus der Demo senden.

Die erzeugte Rechnung sollte einen XML-Anhang namens `factur-x.xml`
enthalten. Vor dem produktiven Einsatz zusätzlich gegen die
ZUGFeRD-Geschäftsregeln und PDF/A validieren. Eine automatische
Migration oder Neuausgabe bestehender produktiver Rechnungen ist nicht
Teil dieser Integration.
