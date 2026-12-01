<?php

namespace Brix\CRM\Business;

use Brix\Core\Type\BrixEnv;
use Brix\CRM\Type\Customer\T_CRM_Customer;
use Brix\CRM\Type\Invoice\T_CRM_Invoice;
use Brix\CRM\Type\T_CrmConfig;
use Lack\Invoice\InvoiceFacet;
use Lack\Invoice\OfferFacet;
use Lack\Invoice\Type\T_Layout;
use Phore\FileSystem\PhoreDirectory;
use Phore\FileSystem\PhoreFile;

class CrmCustomerWrapper
{

    public function __construct(public readonly T_CRM_Customer $customer, public readonly BrixEnv $brixEnv, public readonly T_CrmConfig $config, public readonly PhoreDirectory $customerDir)
    {
    }



    public function createNewInvoice() : string
    {
        $invoice = new T_CRM_Invoice();

        $template = $this->customerDir->withRelativePath("invoice-tpl.yml");
        if ( ! $template->isFile()) {
            throw new \InvalidArgumentException("Customer has no invoice-tpl.yml");
        }
        $invoice = $template->assertFile()->get_yaml(T_CRM_Invoice::class);

        $invoice->invoiceId = "X-" . $this->brixEnv->getState("crm")->increment("invoiceId");
        $invoice->invoiceDate = date("d.m.Y");



        $invoiceDir = $this->customerDir->withRelativePath("inv_new")->assertDirectory(true);
        $invFile = $invoiceDir->withFileName($invoice->invoiceId . ".yml");
        $invFile->set_yaml(phore_dehydrate($invoice));

        return $invoice->invoiceId;
    }

    public function getInvoiceTemplate(): T_CRM_Invoice
    {
        $template = $this->customerDir->withRelativePath("invoice-tpl.yml");
        if (!$template->isFile()) {
            throw new \InvalidArgumentException("Customer has no invoice-tpl.yml");
        }

        return $template->assertFile()->get_yaml(T_CRM_Invoice::class);
    }

    public function createAiInvoiceCreator(T_CRM_Invoice $originalInvoice): AiInvoiceCreator
    {
        return new AiInvoiceCreator(
            $originalInvoice,
            $this->getInvoiceTemplate(),
            $this->customer,
            $this->brixEnv,
            $this->config,
            $this->customerDir,
        );
    }

    public function createNewOffer() : string
    {
        $invoice = new T_CRM_Invoice();

        $template = $this->customerDir->withRelativePath("invoice-tpl.yml");
        if ( ! $template->isFile()) {
            throw new \InvalidArgumentException("Customer has no invoice-tpl.yml");
        }
        $invoice = $template->assertFile()->get_yaml(T_CRM_Invoice::class);

        $invoice->invoiceId = "O-" . $this->brixEnv->getState("crm")->increment("offerId");
        $invoice->invoiceDate = date("d.m.Y");



        $invoiceDir = $this->customerDir->withRelativePath("offers_new")->assertDirectory(true);
        $invFile = $invoiceDir->withFileName($invoice->invoiceId . ".yml");
        $invFile->set_yaml(phore_dehydrate($invoice));

        return $invoice->invoiceId;
    }

    /**
     * @return T_CRM_Invoice[]
     * @throws \Phore\FileSystem\Exception\FilesystemException
     * @throws \Phore\FileSystem\Exception\PathOutOfBoundsException
     */
    public function listNewInvoices () : array {
        $invoiceDir = $this->customerDir->withRelativePath("inv_new")->assertDirectory(true);
        $invoices = [];
        foreach ($invoiceDir->listFiles() as $file) {
            $invoices[] = $file->get_yaml(T_CRM_Invoice::class);
        }
        return $invoices;
    }

   public function getOffer(string $offerId) : T_CRM_Invoice {
        $invoiceDir = $this->customerDir->withRelativePath("offers_new")->assertDirectory(true);
        $invFile = $invoiceDir->withFileName($offerId . ".yml");
        return $invFile->get_yaml(T_CRM_Invoice::class);
    }

    public function getInvoice(string $invId) : T_CRM_Invoice {
        $invoiceDir = $this->customerDir->withRelativePath("inv_new")->assertDirectory(true);
        $invFile = $invoiceDir->withFileName($invId . ".yml");
        return $invFile->get_yaml(T_CRM_Invoice::class);
    }

    public function buildInvoice (T_CRM_Invoice $invoice) : string {
        $invoice = self::normalizeInvoiceForBuild($invoice);
        $tentant = $this->config->getTenantById($this->customer->tenant_id);

        $invoiceDir = $this->customerDir->withRelativePath("inv_new")->assertDirectory(true);
        $invFile = $invoiceDir->withFileName($invoice->invoiceId . ".yml");

        $layout = $this->brixEnv->rootDir
            ->withRelativePath($tentant->invoice_layout)
            ->assertFile()
            ->get_yaml(T_Layout::class);
        if (!$layout instanceof T_Layout) {
            throw new \UnexpectedValueException("Invalid invoice layout: " . $tentant->invoice_layout);
        }

        $iv = new InvoiceFacet(
            $layout,
            $this->customer,
            $invoice
        );
        $pdfFile = $invFile->getDirname()->withFileName("Rechnung_" . $this->customer->tenant_id . "_" . $invoice->invoiceId . ".pdf");
        // Fertige Rechnungen werden als Hybrid-PDF mit eingebetteter CII-XML erzeugt.
        $iv->generate($pdfFile, format: 'zugferd');
        return $pdfFile->getUri();
    }


    private static function normalizeInvoiceForBuild(T_CRM_Invoice $invoice): T_CRM_Invoice
    {
        $invoice = clone $invoice;
        foreach ($invoice->items as $key => $item) {
            if ($item->vatCategory === 'S' && in_array($item->vat, [7, 19], true) && $item->vatExemptionReason === '') {
                $invoice->items[$key] = clone $item;
                $invoice->items[$key]->vatExemptionReason = false;
            }
        }

        return $invoice;
    }

    public function getInvoicePdfFile(string $invId) : PhoreFile {
        $invoiceDir = $this->customerDir->withRelativePath("inv_new")->assertDirectory(false);
        $pdfFile = $invoiceDir->withFileName("Rechnung_" . $this->customer->tenant_id . "_" . $invId . ".pdf");
        return $pdfFile->assertFile();
    }


    public function buildOffer(T_CRM_Invoice $offer) : string {
        $tentant = $this->config->getTenantById($this->customer->tenant_id);

        $invoiceDir = $this->customerDir->withRelativePath("offers_new")->assertDirectory(true);
        $invFile = $invoiceDir->withFileName($offer->invoiceId . ".yml");

        $layout = $this->brixEnv->rootDir
            ->withRelativePath($tentant->invoice_layout)
            ->assertFile()
            ->get_yaml(T_Layout::class);
        if (!$layout instanceof T_Layout) {
            throw new \UnexpectedValueException("Invalid invoice layout: " . $tentant->invoice_layout);
        }

        $iv = new OfferFacet(
            $layout,
            $this->customer,
            $offer
        );
        $pdfFile = $invFile->getDirname()->withFileName("Angebot_" . $this->customer->tenant_id . "_" . $offer->invoiceId . ".pdf");
        $iv->generate($pdfFile);
        return $pdfFile->getUri();
    }

}
