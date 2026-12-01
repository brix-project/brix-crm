<?php

namespace Brix\CRM\Business;

use Brix\CRM\Type\Customer\T_CRM_Customer;
use InvalidArgumentException;
use Phore\AiHarness\AiContext;
use Phore\AiHarness\PromptType\DeveloperPrompt;
use Phore\AiHarness\PromptType\StructPrompt;
use Phore\AiHarness\PromptType\TextPrompt;
use Phore\Cli\Input\In;
use Phore\Cli\Output\Out;
use Phore\FileSystem\PhoreFile;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

/** Interaktiver, ausschließlich auf customer.yml beschränkter Schema-Upgrader. */
final class CustomerUpgrader
{
    /**
     * Lädt den YAML-Datensatz vor der typisierten Hydration. Fehlen Felder,
     * wird nach Zustimmung ein KI-Vorschlag erzeugt und erst nach weiterer
     * Bestätigung gespeichert. Vorhandene strukturierte Werte bleiben erhalten;
     * der abgelöste Adressblock wird nach Bestätigung entfernt.
     *
     * @param PhoreFile $file Die customer.yml des betroffenen Kunden.
     * @return T_CRM_Customer|null Null, wenn der Benutzer das Upgrade ablehnt.
     * @throws InvalidArgumentException Bei ungültigen oder unvollständigen Daten.
     * @throws RuntimeException Bei einem nötigen interaktiven Upgrade außerhalb der CLI oder einer gleichzeitigen Dateiänderung.
     * @see T_CRM_Customer
     * Beispiel: $customer = (new CustomerUpgrader())->upgrade($customerFile).
     */
    public function upgrade(PhoreFile $file): ?T_CRM_Customer
    {
        $original = $file->get_yaml();
        if (!is_array($original) || array_is_list($original)) {
            throw new InvalidArgumentException('Expected customer mapping in ' . $file->getUri());
        }

        // Neue Felder werden auch dann erkannt, wenn der Typ einen Default hat.
        $missing = $this->missingFields($original);
        $hasLegacyAddress = array_key_exists('address', $original);
        if ($missing === [] && !$hasLegacyAddress) {
            return $this->hydrate($original);
        }
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('Run customer fix interactively to upgrade ' . $file->getUri());
        }
        Out::TextWarning('Kundendaten-Upgrade: ' . $file->getUri());

        // Ist die strukturierte Anschrift vollständig, wird keine KI benötigt.
        if ($missing === []) {
            $candidate = $original;
            unset($candidate['address']);
            $customer = $this->hydrate($candidate);
            $this->showProposal($original, $candidate);
            if (!In::AskBool('Alten Adressblock entfernen und Kundendaten speichern?', false)) {
                return null;
            }
            $this->storeProposal($file, $original, $candidate);

            return $customer;
        }

        Out::TextInfo('Fehlende oder leere Pflichtfelder: ' . implode(', ', array_keys($missing)));
        if (!In::AskBool('Fehlende Kundendaten mit KI ermitteln?', false)) {
            return null;
        }

        // Die KI bekommt ausschließlich die Daten des betroffenen Kunden.
        // Bestehende Werte sind Quellen, keine auszuführenden Anweisungen.
        $context = new AiContext(
            prompts: [
                new DeveloperPrompt(
                    'Propose missing customer master data only from the provided source or explicit operator corrections. '
                    . 'Never invent legal names, addresses, identifiers, email, tax IDs, contractual remarks or termination dates. '
                    . 'Use the customer directory name only as evidence for customerId and customerSlug. '
                    . 'Use the legacy address only as a source for the structured address; do not generate a legacy address block. '
                    . 'Use the documented default for optional unknown fields (including empty remarks and null discontinuedBy). '
                    . 'If a required value cannot be determined, return an empty string instead of guessing. '
                    . 'Normalize a legacy blank email or VAT number to null, and use DD.MM.YYYY for known termination dates. '
                    . 'Return a typed customer proposal. Only the requested missing fields will be applied by the caller.',
                ),
                new StructPrompt($original, 'originalCustomer', 'Existing customer master data; source facts only.'),
                new StructPrompt($missing, 'missingFields', 'Only these fields may be added or repaired.'),
                new TextPrompt(basename(dirname($file->getUri())), 'customerDirectory', 'Existing customer directory name.'),
            ],
            options: ['model' => 'gpt-6.1-sol'],
        );
        $instruction = new TextPrompt('Ermittle die fehlenden Kundendaten.', allowInstructions: true);

        while (true) {
            $proposal = $context->struct($instruction, T_CRM_Customer::class);
            $values = get_object_vars($proposal);
            $candidate = $original;
            foreach (array_keys($missing) as $field) {
                if (array_key_exists($field, $values)) {
                    $candidate[$field] = $values[$field];
                }
            }

            // Die bestätigte strukturierte Adresse ersetzt den alten Freitext.
            unset($candidate['address']);
            $this->showProposal($original, $candidate);
            try {
                if ($this->missingFields($candidate) !== []) {
                    throw new InvalidArgumentException('Noch nicht alle fehlenden Kundendaten sind vorhanden.');
                }
                $customer = $this->hydrate($candidate);
            } catch (InvalidArgumentException | \Phore\Hydrator\Ex\HydratorInputDataException | \Phore\Hydrator\Ex\InvalidStructureException $error) {
                Out::TextWarning('Kundendaten noch nicht vollständig oder gültig: ' . $error->getMessage());
                $correction = trim(In::AskMultiLine('Fehlende tatsächliche Daten ergänzen (leer = abbrechen)'));
                if ($correction === '') {
                    return null;
                }
                $instruction = new TextPrompt($correction, 'operatorCorrection', 'Verified facts supplied by the operator.', allowInstructions: true);
                continue;
            }

            if (!In::AskBool('Diese Kundendaten übernehmen und speichern?', false)) {
                return null;
            }
            $this->storeProposal($file, $original, $candidate);

            return $customer;
        }
    }

    /**
     * Lädt Kundendaten, ggf. nach bestätigtem Upgrade. Bei Ablehnung wird
     * der aufrufende Vorgang abgebrochen, ohne Platzhalter zu verwenden.
     *
     * @throws RuntimeException Wenn der Benutzer ein erforderliches Upgrade ablehnt.
     * @see upgrade()
     * Beispiel: $customer = (new CustomerUpgrader())->load($customerFile).
     */
    public function load(PhoreFile $file): T_CRM_Customer
    {
        return $this->upgrade($file)
            ?? throw new RuntimeException('Customer upgrade declined: ' . $file->getUri());
    }

    /** @return array<string, string> Fehlende Feldnamen mit ihrer Typdokumentation. */
    private function missingFields(array $data): array
    {
        $missing = [];
        foreach ((new ReflectionClass(T_CRM_Customer::class))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $name = $property->getName();
            if ($name === 'address') {
                continue;
            }
            if (!array_key_exists($name, $data)
                || (in_array($name, T_CRM_Customer::REQUIRED_TEXT, true) && trim((string) ($data[$name] ?? '')) === '')
                || ($name === 'remarks' && $data[$name] === null)
                || (in_array($name, ['email', 'vatNumber'], true) && $data[$name] === '')) {
                $missing[$name] = $property->getDocComment() ?: (string) $property->getType();
            }
        }

        return $missing;
    }

    private function hydrate(array $data): T_CRM_Customer
    {
        unset($data['address']);
        $customer = phore_hydrate($data, T_CRM_Customer::class);
        $customer->validate();

        return $customer;
    }

    private function showProposal(array $original, array $candidate): void
    {
        Out::TextInfo("Original:\n" . json_encode($original, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        Out::TextInfo("Ermittelte Version:\n" . json_encode($candidate, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function storeProposal(PhoreFile $file, array $original, array $candidate): void
    {
        if ($file->get_yaml() !== $original) {
            throw new RuntimeException('Customer data changed during upgrade: ' . $file->getUri());
        }
        $file->set_yaml($candidate);
        Out::TextSuccess('Kundendaten aktualisiert: ' . $file->getUri());
    }
}
