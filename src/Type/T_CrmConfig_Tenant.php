<?php

namespace Brix\CRM\Type;

class T_CrmConfig_Tenant
{

    /**
     * @var string
     */
    public string $id;

    /**
     * @var string
     */
    public string $pricelist;

    /**
     * @var string
     */
    public string $invoice_layout;

    /**
     * @var string
     */
    public string $invoice_email_tpl = "tpl/invoice_email.txt";

    public string $due_reminder_email_tpl = "tpl/due_email_1.txt";

    public string $due_reminder_email_tpl_2 = "tpl/due_email_2.txt";

    public int $due_reminder_days_1 = 14;

    public int $due_reminder_days_2 = 7;

}
