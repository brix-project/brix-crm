<?php

namespace Brix\CRM\Business;

use Brix\Core\Type\BrixEnv;
use Brix\CRM\Type\Customer\T_CRM_Customer;
use Brix\CRM\Type\Invoice\T_CRM_Invoice;
use Brix\CRM\Type\T_CrmConfig;
use Brix\CRM\Type\T_CrmConfig_Tenant;
use http\Exception\InvalidArgumentException;
use Phore\Cli\Input\In;
use Phore\Cli\Output\Out;
use Phore\FileSystem\PhoreDirectory;
use Phore\FileSystem\PhoreFile;

class CustomerManager
{

    public function __construct(public BrixEnv $brixEnv, public T_CrmConfig $config,  public PhoreDirectory $customersDir)
    {
    }

    public function createCustomer(T_CRM_Customer $customer)
    {

        if ($customer->customerSlug === null || $customer->customerSlug === "") {
            throw new \InvalidArgumentException("customerSlug must be set");
        }
        if ($customer->tenant_id === null || $customer->tenant_id === "") {
            throw new \InvalidArgumentException("tenant_id must be set");
        }
        if ($customer->email === null || $customer->email === "") {
            throw new \InvalidArgumentException("email must be set");
        }


        // Neue Kunden benötigen die strukturierte Rechnungsanschrift.
        foreach (['name', 'street', 'zip', 'city'] as $field) {
            if (trim($customer->$field ?? '') === '') {
                throw new \InvalidArgumentException("Customer {$customer->customerSlug}: $field must be set.");
            }
        }
        // Ältere Mailvorlagen verwenden weiterhin den Adressblock.
        $customer->address = implode("\n", array_filter([
            $customer->name,
            $customer->addressExtra,
            $customer->street,
            $customer->zip . ' ' . $customer->city,
            $customer->country,
        ]));

        $customer->customerId = "K" . $this->brixEnv->getState("crm")->increment("customerId");
        $customerDir = $this->customersDir->withRelativePath($customer->customerId . "-" . $customer->customerSlug)->assertDirectory(true);

        // Check if Template with tenant exisists
        $templateDir = $this->brixEnv->rootDir->withRelativePath($this->config->template_dir . "/". $customer->tenant_id);
        if ($templateDir->exists()) {
            $templateDir->assertDirectory()->copyTo($customerDir);
        }

        $customerFile = $customerDir->withFileName("customer.yml")->set_yaml((array)$customer);
    }



    public function repairCustomers()
    {
        $upgrader = new CustomerUpgrader();
        foreach ($this->customersDir->assertDirectory()->genWalk() as $dir) {
            $customerFile = $dir->withFileName('customer.yml');
            if (!$customerFile->isFile()) {
                continue;
            }
            try {
                $customer = $upgrader->upgrade($customerFile);
                if ($customer === null) {
                    continue;
                }

                // Die bestehende Verzeichnisprüfung bleibt getrennt vom Schema-Upgrade.
                if (!preg_match('/^(K[0-9]+)-(.*)$/D', $dir->getFilename(), $matches)) {
                    throw new \InvalidArgumentException('Cannot parse customer directory: ' . $dir->getUri());
                }
                if ($customer->customerId !== $matches[1] || $customer->customerSlug !== $matches[2]) {
                    Out::TextWarning("Kundenkennung im YAML stimmt nicht mit {$dir->getFilename()} überein.");
                    if (In::AskBool("Kennung auf {$matches[1]} und {$matches[2]} korrigieren?", false)) {
                        $customer->customerId = $matches[1];
                        $customer->customerSlug = $matches[2];
                        $customerFile->set_yaml(phore_dehydrate($customer));
                    }
                }
            } catch (\Exception $error) {
                Out::TextWarning('Customer fix failed for ' . $customerFile->getUri() . ': ' . $error->getMessage());
            }
        }
    }

    /**
     * @param string $filter
     * @return T_CRM_Customer[]
     */
    public function listCustomers(string $filter = "*")
    {
        $customers = [];
        $upgrader = new CustomerUpgrader();
        foreach ($this->customersDir->assertDirectory()->genWalk() as $dir) {
            $customerFile = $dir->withFileName('customer.yml');
            if (!$customerFile->isFile()) {
                continue;
            }

            // Erst ungefilterte YAML-Daten durchsuchen, dann nur Treffer upgraden.
            $data = $customerFile->get_yaml();
            if ($filter !== '*') {
                $match = false;
                foreach ($data as $field) {
                    $text = is_array($field) ? implode(' ', $field) : (string) $field;
                    if (stripos($text, $filter) !== false) {
                        $match = true;
                        break;
                    }
                }
                if (!$match) {
                    continue;
                }
            }
            $customer = $upgrader->upgrade($customerFile);
            if ($customer !== null) {
                $customers[] = $customer;
            }
        }

        return $customers;
    }

    public function getCustomerByInvoiceId(string $invoiceId) : CrmCustomerWrapper {
        foreach ($this->customersDir->assertDirectory()->genWalk() as $dir) {

            $customerFile = $dir->withFileName("customer.yml");
            if ( ! $customerFile->isFile())
                continue;

            $invFile = $dir->withRelativePath("inv_new/" . $invoiceId . ".yml");
            if ( ! $invFile->isFile())
                continue;
            $customer = (new CustomerUpgrader())->load($customerFile);

            return new CrmCustomerWrapper($customer, $this->brixEnv, $this->config, $this->customersDir->withRelativePath($customer->customerId . "-" . $customer->customerSlug)->assertDirectory(false));

        }
        throw new \InvalidArgumentException("No customer found for invoice id '$invoiceId'");
    }


    public function getInvoiceById(string $invoiceId) : T_CRM_Invoice {
        foreach ($this->customersDir->assertDirectory()->genWalk() as $dir) {

            $invFile = $dir->withRelativePath("inv_new/" . $invoiceId . ".yml");
            if ( ! $invFile->isFile())
                continue;
            return $invFile->get_yaml(T_CRM_Invoice::class);
        }
        throw new \InvalidArgumentException("No invoice found for invoice id '$invoiceId'");
    }


    public function selectCustomer(string $customerId): CrmCustomerWrapper
    {
        $matches = [];
        foreach ($this->customersDir->assertDirectory()->genWalk() as $dir) {
            $file = $dir->withFileName('customer.yml');
            if (!$file->isFile()) {
                continue;
            }
            $data = $file->get_yaml();
            if (($data['customerId'] ?? null) === $customerId) {
                $matches[] = $file;
            }
        }
        if (count($matches) !== 1) {
            throw new \InvalidArgumentException(count($matches) === 0
                ? "No customer found for id '$customerId'"
                : "Multiple customers found for id '$customerId'");
        }

        return $this->loadCustomer($matches[0]);
    }

    public function selectCustomerLazy(string $query, bool $confirmSingleMatch = true): CrmCustomerWrapper
    {
        $query = trim($query);
        if ($query === '') {
            throw new \InvalidArgumentException('Customer search must not be empty');
        }
        $queryLower = strtolower($query);
        $normalizedQuery = ctype_digit($query) ? 'k' . $queryLower : $queryLower;
        $exactMatches = [];
        $lazyMatches = [];

        // Suchen ist keine Zustimmung, Kundendaten an die KI zu senden.
        foreach ($this->customersDir->assertDirectory()->genWalk() as $dir) {
            $file = $dir->withFileName('customer.yml');
            if (!$file->isFile()) {
                continue;
            }
            $data = $file->get_yaml();
            $id = strtolower((string) ($data['customerId'] ?? ''));
            $slug = strtolower((string) ($data['customerSlug'] ?? ''));
            $entry = ['file' => $file, 'data' => $data];
            if ($id === $queryLower || $id === $normalizedQuery || $slug === $queryLower) {
                $exactMatches[] = $entry;
                continue;
            }
            foreach (['customerId', 'customerSlug', 'email', 'address', 'name', 'street', 'zip', 'city', 'info', 'assets', 'remarks'] as $field) {
                $value = $data[$field] ?? '';
                $text = is_array($value) ? implode(' ', $value) : (string) $value;
                if (stripos($text, $query) !== false) {
                    $lazyMatches[] = $entry;
                    break;
                }
            }
        }

        $matches = $exactMatches !== [] ? $exactMatches : $lazyMatches;
        if ($matches === []) {
            throw new \InvalidArgumentException("No customer found for search '$query'");
        }
        if (count($matches) > 1) {
            // Nummerierte Auswahl funktioniert auch für noch nicht migrierte Kunden.
            foreach ($matches as $index => $match) {
                $data = $match['data'];
                Out::TextInfo(($index + 1) . ': ' . ($data['customerId'] ?? '?') . ' '
                    . ($data['customerSlug'] ?? '') . ' ' . ($data['name'] ?? $data['address'] ?? ''));
            }
            $selection = trim(In::AskLine('Mehrere Treffer. Nummer aus Liste eingeben (leer = abbrechen): '));
            if (!ctype_digit($selection) || !isset($matches[(int) $selection - 1])) {
                throw new \InvalidArgumentException('Customer selection aborted');
            }
            $match = $matches[(int) $selection - 1];
        } else {
            $match = $matches[0];
        }
        $data = $match['data'];
        if ($confirmSingleMatch && !In::AskBool(
            'Rechnung fuer Kunde ' . ($data['customerId'] ?? '?') . ' (' . ($data['customerSlug'] ?? '') . ') erstellen?',
            true,
        )) {
            throw new \InvalidArgumentException('Customer selection aborted');
        }

        return $this->loadCustomer($match['file']);
    }

    private function loadCustomer(PhoreFile $file): CrmCustomerWrapper
    {
        $customer = (new CustomerUpgrader())->load($file);

        return new CrmCustomerWrapper($customer, $this->brixEnv, $this->config, $file->getDirname()->asDirectory());
    }
}
