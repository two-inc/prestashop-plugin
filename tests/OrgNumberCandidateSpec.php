<?php

declare(strict_types=1);

require_once __DIR__ . '/../controllers/front/orderintent.php';

/**
 * TWO-27751: a value that is no organisation number, such as the company name
 * a shop keeps in the address `dni`, never reaches Two as one. The buyer is
 * asked to pick their company instead, as when no number is known.
 */
final class OrgNumberCandidateSpec
{
    private const ADDRESS_ID = 7411;

    private const CART_ID = 7412;

    private const CUSTOMER_ID = 7413;

    private const CURRENCY_ID = 826;

    private const COUNTRY_ID = 17;

    private const NAME = 'Examplebakery';

    public static function runAll(): void
    {
        self::testHelperTable();
        self::testTwo27751CompanyNameInDniIsNeverSent();
        self::testARealNumberInDniIsStillSent();
    }

    private static function testHelperTable(): void
    {
        $cases = [
            // [candidate, company name, expected, description]
            ['Example Trading Ltd', 'Other Name', false, 'a company name is rejected'],
            ['Examplebakery', 'Examplebakery', false, 'a one-word company name is rejected'],
            ['Examplebakery', 'Examplebakery BV', false, 'a word with no digit is rejected'],
            ['12345678', 'Example BV', true, 'a NL KVK number is kept'],
            ['123456789', 'Example AS', true, 'a NO organisation number is kept'],
            ['SC123456', 'Example Ltd', true, 'a GB company number is kept'],
            ['HRB 12345', 'Example GmbH', true, 'a DE register number is kept'],
            ['TWO:abc', 'Example', true, 'a TWO: identifier is kept'],
            ['two:abc', 'Example', true, 'a lower-case two: identifier is kept'],
            ['', 'Example', false, 'empty is rejected'],
            ['   ', 'Example', false, 'whitespace only is rejected'],
            ['12345678', '12345678', false, 'digits equal to the company name are rejected'],
            [' 12345678 ', '12345678', false, 'digits equal to the name after trimming are rejected'],
            ['Ab12345', 'AB12345', false, 'the name comparison ignores case'],
        ];
        $module = self::module();
        foreach ($cases as [$candidate, $name, $expected, $description]) {
            TinyAssert::same($expected, $module->isTwoUsableOrgNumberCandidate($candidate, $name), $description);
        }
    }

    /**
     * The regression: an address whose `dni` holds the one-word company name.
     * The resolver, the address save, and the order intent (with the form
     * carrying the browser's copy of `dni`, or nothing) all treat it as no number,
     * so the intent asks the buyer to pick their company.
     */
    private static function testTwo27751CompanyNameInDniIsNeverSent(): void
    {
        self::seed(self::NAME);
        $resolved = self::module()->getTwoCheckoutCompanyData(new Address(self::ADDRESS_ID));
        TinyAssert::same('', $resolved['organization_number'], 'the resolver sent the name in dni as the org number');

        self::runAddressSave(self::NAME, self::NAME);
        TinyAssert::same('', (string) TwoSessionRecord::get('company', 'id'), 'the address save stored the name as the org number');

        foreach (['form carries the dni copy' => self::NAME, 'form carries nothing' => ''] as $description => $posted) {
            self::seed(self::NAME);
            $controller = self::runIntent(['company' => self::NAME, 'companyid' => $posted]);

            TinyAssert::same('incomplete_company', (string) ($controller->emitted[0]['status'] ?? ''), $description . ': the buyer was not asked to pick');
            $sent = (string) json_encode($controller->emitted);
            TinyAssert::false(strpos($sent, '"organization_number":"' . self::NAME . '"') !== false, $description . ': the name went out as the org number');
        }
    }

    /** Control: a rule that refused everything would pass the regression above. */
    private static function testARealNumberInDniIsStillSent(): void
    {
        self::seed('12345678');
        $resolved = self::module()->getTwoCheckoutCompanyData(new Address(self::ADDRESS_ID));
        TinyAssert::same('12345678', $resolved['organization_number'], 'the resolver dropped a real number');

        $controller = self::runIntent(['company' => self::NAME, 'companyid' => '']);
        TinyAssert::same('', (string) ($controller->emitted[0]['status'] ?? ''), 'the intent refused a real number');
        TinyAssert::true(strpos((string) json_encode($controller->emitted), '12345678') !== false, 'the real number did not go out');
    }

    /* ---- fixtures ---- */

    private static function seed(string $dni): void
    {
        StubStore::reset();
        PrestaShopLogger::reset();
        Tools::resetTestValues();
        StubStore::$cartRecords = [];
        StubStore::$countries[self::COUNTRY_ID] = 'GB';
        StubStore::$currencies[self::CURRENCY_ID] = ['iso_code' => 'GBP', 'loaded' => true];
        StubStore::$addresses[self::ADDRESS_ID] = [
            'id_customer' => self::CUSTOMER_ID,
            'id_country' => self::COUNTRY_ID,
            'company' => self::NAME,
            'dni' => $dni,
            'address1' => '1 High Street',
            'city' => 'London',
            'postcode' => 'EC1A 1BB',
            'phone' => '+447000000000',
            'loaded' => true,
        ];
        StubStore::$customers[self::CUSTOMER_ID] = [
            'email' => 'buyer@example.com',
            'firstname' => 'Sam',
            'lastname' => 'Reed',
            'secure_key' => 'secure-key-7413',
            'loaded' => true,
        ];
        StubStore::$carts[self::CART_ID] = [
            'id_customer' => self::CUSTOMER_ID,
            'id_currency' => self::CURRENCY_ID,
            'id_address_invoice' => self::ADDRESS_ID,
            'id_address_delivery' => self::ADDRESS_ID,
            'id_carrier' => 0,
            'id_lang' => 1,
        ];
        Context::getContext()->cookie = new Cookie();
        Context::getContext()->cart = new Cart(self::CART_ID);
    }

    private static function module(): TwopaymentTestHarness
    {
        return new TwopaymentTestHarness();
    }

    private static function runAddressSave(string $company, string $companyId): void
    {
        Tools::resetTestValues();
        Tools::setTestValue('companyid', $companyId);
        $address = new stdClass();
        $address->company = $company;
        $address->id = self::ADDRESS_ID;
        $address->id_country = self::COUNTRY_ID;
        self::module()->hookActionCustomerAddressSave(['address' => $address]);
    }

    private static function runIntent(array $values)
    {
        Tools::resetTestValues();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Tools::setTestValue('ajax', 1);
        Tools::setTestValue('action', 'checkOrderIntent');
        Tools::setTestValue('token', Tools::getToken(false));
        Tools::setTestValue('id_address_invoice', self::ADDRESS_ID);
        foreach ($values as $key => $value) {
            Tools::setTestValue($key, $value);
        }

        $controller = new class extends TwopaymentOrderintentModuleFrontController {
            /** @var array<int,array> */
            public array $emitted = [];

            public function sendJsonResponse($content)
            {
                $decoded = json_decode((string) $content, true);
                $this->emitted[] = is_array($decoded) ? $decoded : ['raw' => $content];

                throw new StubOrderIntentResponded('order intent response sent');
            }
        };
        $controller->module = new class extends TwopaymentTestHarness {
            public function getTwoIntentOrderData($cart, $customer, $currency, $address)
            {
                return [
                    'gross_amount' => '120.00',
                    'net_amount' => '100.00',
                    'tax_amount' => '20.00',
                    'discount_amount' => '0.00',
                    'currency' => 'GBP',
                    'buyer' => ['company' => [
                        'company_name' => (string) $address->company,
                        'country_prefix' => 'GB',
                        'organization_number' => (string) $address->companyid,
                        'website' => '',
                    ]],
                    'billing_address' => ['country' => 'GB', 'city' => 'London'],
                    'shipping_address' => ['country' => 'GB', 'city' => 'London'],
                    'line_items' => [],
                ];
            }
        };

        try {
            $controller->postProcess();
        } catch (StubOrderIntentResponded $responded) {
        }

        return $controller;
    }
}
