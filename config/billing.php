<?php

/*
 * Rental plans. All prices are in rupees, before GST.
 * Customers pay Meta directly for WhatsApp conversations; these plans are only for the panel.
 * A limit of null means unlimited.
 */
return [
    'currency' => 'INR',

    // One-time setup fee (OTC) in rupees, added to a customer's first paid plan. 0 = none.
    'setup_fee' => (float) env('BILLING_SETUP_FEE', 0),

    'trial_days' => (int) env('BILLING_TRIAL_DAYS', 14),
    'trial_plan' => 'growth', // limits used during the free trial

    // Off (default): new sign-ups choose a plan and pay for it at once, there is no free trial.
    // On, card first: new sign-ups add a card, get a short trial, then the card is debited for the
    // period they chose (1, 3, 6, 12 or 24 months) and again each time that period ends.
    // Off until BILLING_CARD_TRIAL=true. Existing customers keep the rules they signed up with.
    'card_trial' => [
        'enabled' => (bool) env('BILLING_CARD_TRIAL', false),
        'days' => (int) env('BILLING_CARD_TRIAL_DAYS', 3),
        'messages' => (int) env('BILLING_CARD_TRIAL_MESSAGES', 50), // in total, not per day
        'min_months' => (int) env('BILLING_CARD_MIN_MONTHS', 3), // monthly billing only: paid months before a cancellation takes effect; 0 = any time
        // Card debits above this many rupees (with GST) need the customer's approval at the bank every time (RBI rule),
        // so larger plans are paid at once instead, with a refund window in place of the free trial.
        'auto_debit_max' => 15000,
        'refund_days' => 3,
        'grace_days' => 4, // access stays while Razorpay retries a failed debit (once a day for 3 days)
    ],

    // Paying for several months at once. Our own customers pay each plan's 'totals' (or monthly 'rates') below;
    // the discount here applies to reseller prices and costs. 'offered' => false: only resellers and existing plans use it.
    'cycles' => [
        'monthly' => ['label' => 'Monthly', 'months' => 1, 'discount' => 0, 'offered' => false],
        'quarterly' => ['label' => 'Quarterly', 'months' => 3, 'discount' => 10, 'offered' => false],
        'halfyearly' => ['label' => '6 months', 'months' => 6, 'discount' => 15],
        'yearly' => ['label' => '1 year', 'months' => 12, 'discount' => 20],
        'biennial' => ['label' => '2 years', 'months' => 24, 'discount' => 36], // 20% below yearly
    ],

    // price: rupees per month, the list price for resellers. totals: what our own customers pay for the whole period.
    // offered => false: closed for our own new customers. resellers => false: not sold through resellers.
    'plans' => [
        'starter' => [
            'offered' => false,
            'name' => 'Basic', 'price' => (int) env('PLAN_STARTER_PRICE', 999),
            'rates' => ['quarterly' => 949, 'halfyearly' => 899, 'yearly' => 799, 'biennial' => 639], // rupees per month when paid together
            'tagline' => 'For small shops getting started',
            'limits' => ['numbers' => 1, 'members' => 2, 'contacts' => 5000, 'flows' => 3],
            'features' => ['Bulk campaigns', 'Live chat', 'Templates', 'Basic automations'],
        ],
        'growth' => [
            'name' => 'Growth', 'price' => (int) env('PLAN_GROWTH_PRICE', 1499), 'popular' => true,
            'rates' => ['quarterly' => 1424],
            'totals' => ['halfyearly' => 7500, 'yearly' => 12000, 'biennial' => 20000],
            'tagline' => 'For growing teams',
            'limits' => ['numbers' => 2, 'members' => 5, 'contacts' => 25000, 'flows' => 15],
            'features' => ['Bulk campaigns', 'Live chat', 'Templates', 'Chatbot builder', 'Automations: replies, drip & dates'],
        ],
        'pro' => [
            'name' => 'Pro', 'price' => (int) env('PLAN_PRO_PRICE', 1999),
            'rates' => ['quarterly' => 1899],
            'totals' => ['halfyearly' => 9000, 'yearly' => 15000, 'biennial' => 25000],
            'crm' => true,
            'tagline' => 'For agencies and large teams',
            'limits' => ['numbers' => 5, 'members' => 15, 'contacts' => null, 'flows' => null],
            'features' => ['Everything in Growth', 'CRM: pipeline & follow-ups', 'Unlimited contacts', 'Unlimited chatbots', 'Priority support'],
        ],
        'premium' => [
            'name' => 'Premium', 'price' => 2499, 'resellers' => false,
            'totals' => ['halfyearly' => 12000, 'yearly' => 18000, 'biennial' => 30000],
            'crm' => true,
            'tagline' => 'For businesses with many numbers',
            'limits' => ['numbers' => 10, 'members' => 30, 'contacts' => null, 'flows' => null],
            'features' => ['Everything in Pro', 'Twice the WhatsApp numbers', 'Twice the team members'],
        ],
    ],

    'limit_labels' => ['numbers' => 'WhatsApp numbers', 'members' => 'Team members', 'contacts' => 'Contacts', 'flows' => 'Chatbot flows'],

    // false: the owner makes invoices by hand, outside the panel. true: every payment creates a GST invoice here
    // (fill the BILLING_SELLER_* values first).
    'auto_invoice' => (bool) env('BILLING_AUTO_INVOICE', false),

    // GST invoice details of the panel owner (seller).
    'gst_rate' => 18,
    'seller' => [
        'name' => env('BILLING_SELLER_NAME', 'Shree Deep Infotech'),
        'gstin' => env('BILLING_SELLER_GSTIN'),
        'address' => env('BILLING_SELLER_ADDRESS'),
        'state' => env('BILLING_SELLER_STATE'),
        'email' => env('BILLING_SELLER_EMAIL'),
        'sac' => env('BILLING_SAC', '998315'),
        'invoice_prefix' => env('BILLING_INVOICE_PREFIX', 'INV'),
    ],

    // Payment gateways. Keys only in .env, never in the code.
    'razorpay' => [
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
    ],
    'cashfree' => [
        'app_id' => env('CASHFREE_APP_ID'),
        'secret_key' => env('CASHFREE_SECRET_KEY'),
        'sandbox' => (bool) env('CASHFREE_SANDBOX', true),
        'api_version' => '2023-08-01',
    ],

    // Lets you try the whole flow on your computer without a gateway (APP_ENV=local only).
    'test_payments' => (bool) env('BILLING_TEST_PAYMENTS', true),

    'states' => [
        'Andaman and Nicobar Islands', 'Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chandigarh', 'Chhattisgarh',
        'Dadra and Nagar Haveli and Daman and Diu', 'Delhi', 'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jammu and Kashmir',
        'Jharkhand', 'Karnataka', 'Kerala', 'Ladakh', 'Lakshadweep', 'Madhya Pradesh', 'Maharashtra', 'Manipur', 'Meghalaya',
        'Mizoram', 'Nagaland', 'Odisha', 'Puducherry', 'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura',
        'Uttar Pradesh', 'Uttarakhand', 'West Bengal', 'Outside India',
    ],
];
