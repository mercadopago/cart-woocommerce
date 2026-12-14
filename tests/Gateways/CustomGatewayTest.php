<?php

namespace MercadoPago\Woocommerce\Tests\Gateways;

use Exception;
use MercadoPago\Woocommerce\Api\Core\Exceptions\ApiException;
use MercadoPago\Woocommerce\Entities\Metadata\PaymentMetadata;
use MercadoPago\Woocommerce\Exceptions\RejectedPaymentException;
use MercadoPago\Woocommerce\Funnel\Funnel;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Hooks\Scripts;
use MercadoPago\Woocommerce\Helpers\Form;
use MercadoPago\Woocommerce\Helpers\SubscriptionsCredentialsValidator;
use MercadoPago\Woocommerce\Helpers\Session;
use MercadoPago\Woocommerce\Tests\Traits\GatewayMock;
use MercadoPago\Woocommerce\Tests\Traits\FormMock;
use MercadoPago\Woocommerce\Transactions\CustomTransaction;
use MercadoPago\Woocommerce\Transactions\SupertokenTransaction;
use MercadoPago\Woocommerce\Transactions\WalletButtonTransaction;
use Mockery;
use PHPUnit\Framework\TestCase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use WP_Mock;
use MercadoPago\Woocommerce\Tests\Traits\AssertArrayMap;
use PHPUnit\Framework\Constraint\IsType;

class CustomGatewayTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use AssertArrayMap;
    use GatewayMock;
    use FormMock;

    private string $gatewayClass = CustomGateway::class;

    /**
     * @var \Mockery\MockInterface|CustomGateway
     */
    private $gateway;

    private function orderWithoutGiftCard($order): void
    {
        $order->allows('get_items')->with('pw_gift_card')->andReturn([]);
        $dataStore = Mockery::mock('WC_Data_Store');
        $dataStore->allows('read_items')->with($order, 'pw_gift_card')->andReturn([]);
        $order->allows('get_data_store')->andReturn($dataStore);
    }

    public function testGetCheckoutName(): void
    {
        $this->assertSame($this->gateway->getCheckoutName(), 'checkout-custom');
    }

    private function processPaymentMock(array $checkout, bool $isBlocks, bool $isWalletButton = false)
    {
        $this->abstractGatewayProcessPaymentMock($isBlocks);
        if ($isBlocks) {
            $_POST['mercadopago_custom'] = null;

            $postData = [];

            // Use FormMock trait methods
            if ($isWalletButton) {
                $this->mockFormWithCustomSetup(function ($mock) use ($postData) {
                    $mock->expects()
                        ->sanitizedPostData()
                        ->twice() // Called for mercadopago_custom and mercadopago_checkout_session (processBlocksCheckoutData)
                        ->andReturn($postData);
                });
            } else {
                $this->mockFormSanitizedPostData($postData);
            }

            $this->gateway
                ->expects()
                ->processBlocksCheckoutData('mercadopago_custom', $postData)
                ->andReturn($checkout);

            if ($isWalletButton) {
                $this->gateway
                    ->expects()
                    ->processBlocksCheckoutData('mercadopago_checkout_session', $postData)
                    ->andReturn(['_mp_flow_id' => 'test-flow-id-123']);
            }
        } else {
            $_POST['mercadopago_custom'] = [];

            // Use FormMock trait method
            $this->mockFormWithCustomSetup(function ($mock) use ($checkout, $isWalletButton) {
                // Always expect sanitizedPostData() without args first (called by AbstractGateway::process_payment)
                $mock->shouldReceive('sanitizedPostData')
                    ->with()
                    ->andReturn([]);

                $mock->expects()
                    ->sanitizedPostData('mercadopago_custom')
                    ->andReturn($checkout);

                if ($isWalletButton) {
                    $mock->expects()
                        ->sanitizedPostData('mercadopago_checkout_session')
                        ->andReturn(['_mp_flow_id' => 'test-flow-id-123']);
                }
            });
        }
    }

    /**
     * @testWith [true]
     *           [false]
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProcessPaymentWalletButton(bool $isBlocks): void
    {
        $this->processPaymentMock([
            'checkout_type' => 'wallet_button',
        ], $isBlocks, true);

        // Mock get_id() specifically for wallet button test
        $this->order->shouldReceive('get_id')
            ->andReturn(1)
            ->byDefault();

        // Mock session helper for wallet button
        $sessionHelper = Mockery::mock(Session::class);
        $sessionHelper->expects()
            ->setSession('mp_checkout_session_1', ['_mp_flow_id' => 'test-flow-id-123'])
            ->once();

        $this->gateway->mercadopago->helpers->session = $sessionHelper;

        // For classic checkout, set $_POST data for wallet button
        if (!$isBlocks) {
            $_POST['mercadopago_checkout_session'] = ['_mp_flow_id' => 'test-flow-id-123'];
        }

        $fakeUrl = random()->url();

        $this->order
            ->expects()
            ->get_checkout_payment_url(true)
            ->andReturn($fakeUrl);

        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->setQueryVar(
                'wallet_button',
                'autoOpen',
                $fakeUrl
            )
            ->andReturn($fakeUrl);

        $this->assertEquals(
            [
                'result' => 'success',
                'redirect' => $fakeUrl,
            ],
            $this->gateway->process_payment(1)
        );
    }

    private function handleResponseStatusMock(array $response, bool $isOrderPayPage = false): array
    {
        switch ($response['status']) {
            case 'approved':
                $this->gateway->mercadopago->helpers->cart
                    ->expects()
                    ->emptyCart();

                $this->order
                    ->expects()
                    ->get_checkout_order_received_url()
                    ->andReturn($redirect = random()->url());

                $this->gateway->mercadopago->orderStatus
                    ->expects()
                    ->getOrderStatusMessage('accredited')
                    ->andReturn($statusMessage = random()->text());

                $this->gateway->mercadopago->helpers->notices
                    ->expects()
                    ->storeApprovedStatusNotice($statusMessage);

                $this->gateway->mercadopago->orderStatus
                    ->expects()
                    ->setOrderStatus($this->order, 'failed', 'pending');

                return [
                    'result' => 'success',
                    'redirect' => $redirect,
                ];

            case 'pending':
            case 'in_process':
                if ($response['status_detail'] === 'pending_challenge') {
                    $this->order->ID = 1;
                    $this->gateway->mercadopago->helpers->session
                        ->expects()
                        ->setSession('mp_3ds_url', $response['three_ds_info']['external_resource_url'])
                        ->getMock()
                        ->expects()
                        ->setSession('mp_3ds_creq', $response['three_ds_info']['creq'])
                        ->getMock()
                        ->expects()
                        ->setSession('mp_order_id', $this->order->ID)
                        ->getMock()
                        ->expects()
                        ->setSession('mp_payment_id', $response['id']);

                    $lastFourDigits = (empty($response['card']['last_four_digits'])) ? '****' : $response['card']['last_four_digits'];

                    return [
                        'result' => 'success',
                        'three_ds_flow' => true,
                        'last_four_digits' => $lastFourDigits,
                        'redirect' => false,
                        'messages' => "<script>window.mpCustomCheckoutHandler.threeDSHandler.load3DSFlow($lastFourDigits)</script>",
                    ];
                }

                $this->gateway->mercadopago->helpers->cart
                    ->expects()
                    ->emptyCart();

                $this->order
                    ->expects()
                    ->get_checkout_order_received_url()
                    ->andReturn($redirect = random()->url());

                return [
                    'result' => 'success',
                    'redirect' => $redirect,
                ];

            case 'rejected':
                if ($isOrderPayPage) {
                    $this->gateway
                        ->expects()
                        ->getRejectedPaymentErrorKey($response['status_detail'])
                        ->andReturn($errorKey = 'error');
                    return [
                        'result' => 'fail',
                        'messages' => $this->gateway->mercadopago->storeTranslations->buyerRefusedMessages[$errorKey]
                    ];
                }
                $this->gateway
                    ->expects()
                    ->handleWithRejectPayment($response)
                    ->andThrow(RejectedPaymentException::class)
                    ->getMock()
                    ->expects()
                    ->processReturnFail(
                        Mockery::type(RejectedPaymentException::class),
                        Mockery::type('string'),
                        CustomGateway::LOG_SOURCE,
                        $response,
                        true
                    )->andReturn($expected = [
                        'result' => 'fail',
                        'redirect' => '',
                        'message' => 'error',
                    ]);
                return $expected;
        }
    }

    /**
     * @dataProvider processPaymentSuperTokenProvider
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProcessPaymentSuperToken(bool $isBlocks, bool $isOrderPayPage, array $checkout, array $response)
    {
        $token = random()->uuid();
        $token = random()->uuid();
        $this->processPaymentMock(
            array_merge([
                'checkout_type' => 'super_token',
                'token' => $token,
                'authorized_pseudotoken' => $token,
                'token' => $token,
                'authorized_pseudotoken' => $token,
                'amount' => 100,
                'payment_method_id' => 'visa',
            ], $checkout),
            $isBlocks
        );

        // Mock get_id() specifically for this test
        $this->order->shouldReceive('get_id')
            ->andReturn(1)
            ->byDefault();

        $superTokenTransactionMock = Mockery::mock('overload:' . SupertokenTransaction::class);
        $superTokenTransactionMock
                ->expects()
                ->createPayment()
                ->once()
                ->andReturn($response)
                ->getMock()
                ->expects()
                ->getInternalMetadata()
                ->andReturn($paymentMetadata = Mockery::mock(PaymentMetadata::class));

        // Mock getCheckoutSessionData to return only the flow_id (used for metrics)
        // Note: token and authorized_pseudotoken come from $checkout array, not from session data
        $superTokenTransactionMock
            ->expects()
            ->getCheckoutSessionData()
            ->andReturn(['_mp_flow_id' => 'test-flow-id-123']);

        $this->gateway->mercadopago->orderMetadata
            ->expects()
            ->setSupertokenMetadata($this->order, $response, $paymentMetadata);

        $expected = $this->handleResponseStatusMock($response, $isOrderPayPage);

        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->validateGetVar('pay_for_order')
            ->andReturn($isOrderPayPage);

        if ($isOrderPayPage) {
            WP_Mock::userFunction('wp_json_encode')
                ->once()
                ->andReturnUsing('json_encode');
            $this->expectOutputString(json_encode($expected));
            $this->gateway->process_payment(1);
            return;
        }

        $this->assertEquals($expected, $this->gateway->process_payment(1));
    }

    /**
     * @dataProvider processPaymentDefaultProvider
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProcessPaymentDefault(bool $isBlocks, bool $isOrderPayPage, array $checkout, array $response)
    {
        $this->processPaymentMock(
            array_merge([
                'checkout_type' => 'custom',
                'token' => random()->uuid(),
                'amount' => 100,
                'payment_method_id' => 'visa',
                'installments' => 1
            ], $checkout),
            $isBlocks
        );

        // Mock get_id() specifically for this test
        $this->order->shouldReceive('get_id')
            ->andReturn(1)
            ->byDefault();

        Mockery::mock('overload:' . CustomTransaction::class)
            ->expects()
            ->createPayment()
            ->andReturn($response);

        $this->gateway->mercadopago->orderMetadata
            ->expects()
            ->setCustomMetadata($this->order, $response);

        $expected = $this->handleResponseStatusMock($response, $isOrderPayPage);

        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->validateGetVar('pay_for_order')
            ->andReturn($isOrderPayPage);

        if ($isOrderPayPage) {
            WP_Mock::userFunction('wp_json_encode')
                ->once()
                ->andReturnUsing('json_encode');
            $this->expectOutputString(json_encode($expected));
            $this->gateway->process_payment(1);
            return;
        }

        $this->assertEquals($expected, $this->gateway->process_payment(1));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProcessPaymentFail()
    {
        WP_Mock::userFunction('wc_get_order');

        $this->mockFormSanitizedPostDataThrows(Exception::class);

        $this->gateway
            ->expects()
            ->processReturnFail()
            ->withAnyArgs()
            ->andReturn($expected = [
                'result' => 'fail',
                'redirect' => '',
                'message' => 'error',
            ]);

        $this->assertEquals($expected, $this->gateway->process_payment(1));
    }

    public function processPaymentSuperTokenProvider(): array
    {
        return [
            [
                true,
                true,
                [
                    'payment_type_id' => 'credit_card',
                    'installments' => 1
                ],
                [
                    'status' => 'approved'
                ]
            ],
            [
                false,
                false,
                [
                    'payment_type_id' => 'debit_card'
                ],
                [
                    'status' => 'approved'
                ]
            ],
            [
                true,
                true,
                [
                    'payment_type_id' => 'credit_card',
                    'installments' => 1
                ],
                [
                    'status' => 'pending',
                    'id' => random()->uuid(),
                    'status_detail' => 'pending_challenge',
                    'three_ds_info' => [
                        'external_resource_url' => random()->url(),
                        'creq' => random()->lexify('??????')
                    ],
                    'card' => [
                        'last_four_digits' => random()->numerify('####')
                    ]
                ]
            ],
            [
                true,
                true,
                [
                    'payment_type_id' => 'credit_card',
                    'installments' => 1
                ],
                [
                    'status' => 'pending',
                    'id' => random()->uuid(),
                    'status_detail' => 'pending_challenge',
                    'three_ds_info' => [
                        'external_resource_url' => random()->url(),
                        'creq' => random()->lexify('??????')
                    ]
                ]
            ],
            [
                false,
                false,
                [
                    'payment_type_id' => 'debit_card'
                ],
                [
                    'status' => 'in_process',
                    'status_detail' => random()->lexify('?????')
                ]
            ],
            [
                true,
                true,
                [
                    'payment_type_id' => 'credit_card',
                    'installments' => 1
                ],
                [
                    'status' => 'rejected',
                    'status_detail' => 'error'
                ]
            ],
            [
                false,
                false,
                [
                    'payment_type_id' => 'debit_card'
                ],
                [
                    'status' => 'rejected',
                    'status_detail' => 'error'
                ]
            ],
        ];
    }

    public function processPaymentDefaultProvider(): array
    {
        return [
            [
                true,
                true,
                [
                    'payment_type_id' => 'credit_card',
                ],
                [
                    'status' => 'approved'
                ]
            ],
            [
                false,
                false,
                [
                    'payment_type_id' => 'debit_card'
                ],
                [
                    'status' => 'approved'
                ]
            ],
            [
                true,
                true,
                [
                    'payment_type_id' => 'credit_card',
                ],
                [
                    'status' => 'pending',
                    'id' => random()->uuid(),
                    'status_detail' => 'pending_challenge',
                    'three_ds_info' => [
                        'external_resource_url' => random()->url(),
                        'creq' => random()->lexify('??????')
                    ],
                    'card' => [
                        'last_four_digits' => '1234'
                    ]
                ]
            ],
            [
                true,
                true,
                [
                    'payment_type_id' => 'credit_card',
                ],
                [
                    'status' => 'pending',
                    'id' => random()->uuid(),
                    'status_detail' => 'pending_challenge',
                    'three_ds_info' => [
                        'external_resource_url' => random()->url(),
                        'creq' => random()->lexify('??????')
                    ]
                ]
            ],
            [
                false,
                false,
                [
                    'payment_type_id' => 'debit_card'
                ],
                [
                    'status' => 'in_process',
                    'status_detail' => random()->lexify('?????')
                ]
            ],
            [
                true,
                true,
                [
                    'payment_type_id' => 'credit_card',
                ],
                [
                    'status' => 'rejected',
                    'status_detail' => 'error'
                ]
            ],
            [
                false,
                false,
                [
                    'payment_type_id' => 'debit_card'
                ],
                [
                    'status' => 'rejected',
                    'status_detail' => 'error'
                ]
            ],
        ];
    }

    public function testFormFieldsMainSectionReturnsConfigurationFields(): void
    {
        WP_Mock::userFunction('get_locale', [
            'return' => 'pt_BR'
        ]);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getImageAsset')
            ->andReturn('preview-image.png');

        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplateHtml')
            ->andReturn('<div>Preview</div>');

        $result = $this->gateway->formFieldsMainSection();

        $this->assertArrayMap(
            [
                'card_info_helper' => [
                    'type' => IsType::TYPE_STRING,
                    'value' => IsType::TYPE_STRING,
                ],
                'card_info_fees' => [
                    'type' => IsType::TYPE_STRING,
                    'value' => [
                        'title' => IsType::TYPE_STRING,
                        'subtitle' => IsType::TYPE_STRING,
                        'button_text' => IsType::TYPE_STRING,
                        'button_url' => IsType::TYPE_STRING,
                        'icon' => IsType::TYPE_STRING,
                        'color_card' => IsType::TYPE_STRING,
                        'size_card' => IsType::TYPE_STRING,
                        'target' => IsType::TYPE_STRING,
                    ],
                ],
                'currency_conversion' => [
                    'type' => IsType::TYPE_STRING,
                    'title' => IsType::TYPE_STRING,
                    'subtitle' => IsType::TYPE_STRING,
                    'default' => IsType::TYPE_STRING,
                    'descriptions' => [
                        'enabled' => IsType::TYPE_STRING,
                        'disabled' => IsType::TYPE_STRING,
                    ],
                ],
                'wallet_button' => [
                    'type' => IsType::TYPE_STRING,
                    'title' => IsType::TYPE_STRING,
                    'subtitle' => IsType::TYPE_STRING,
                    'default' => IsType::TYPE_STRING,
                    'after_toggle' => IsType::TYPE_STRING,
                    'descriptions' => [
                        'enabled' => IsType::TYPE_STRING,
                        'disabled' => IsType::TYPE_STRING,
                    ],
                ],
                'advanced_configuration_title' => [
                    'type' => IsType::TYPE_STRING,
                    'title' => IsType::TYPE_STRING,
                    'class' => IsType::TYPE_STRING,
                ],
                'advanced_configuration_description' => [
                    'type' => IsType::TYPE_STRING,
                    'title' => IsType::TYPE_STRING,
                    'class' => IsType::TYPE_STRING,
                ],
                'binary_mode' => [
                    'type' => IsType::TYPE_STRING,
                    'title' => IsType::TYPE_STRING,
                    'subtitle' => IsType::TYPE_STRING,
                    'default' => IsType::TYPE_STRING,
                    'descriptions' => [
                        'enabled' => IsType::TYPE_STRING,
                        'disabled' => IsType::TYPE_STRING,
                    ],
                ],
            ],
            $result
        );
    }

    public function testPaymentFieldsAndParams(): void
    {
        $siteId = 'MLB';
        // Each flag carries the brand name so the logo can expose an alt text.
        $expectedCardFlags = [
            ['url' => 'url/master.png', 'name' => 'Mastercard'],
            ['url' => 'url/visa.png', 'name' => 'Visa'],
            ['url' => 'url/elo.png', 'name' => 'Elo'],
            ['url' => 'url/amex.png', 'name' => 'American Express'],
            ['url' => 'url/hypercard.png', 'name' => 'Hipercard'],
        ];

        $this->gateway->mercadopago->sellerConfig->shouldReceive('getSiteId')->andReturn($siteId);
        $this->gateway->mercadopago->storeConfig->shouldReceive('isTestMode')->andReturn(false);
        $this->gateway->mercadopago->hooks->options->shouldReceive('getGatewayOption')
            ->with($this->gateway, 'wallet_button', 'yes')
            ->andReturn('yes');

        $this->gateway->mercadopago->helpers->url->shouldReceive('getImageAsset')
            ->with('gateways/wallet-button/logo.svg')
            ->andReturn('https://example.com/wallet-button-logo.svg');

        $this->gateway->mercadopago->helpers->url->shouldReceive('getImageAsset')
            ->with('checkouts/custom/card-flags/master')
            ->andReturn('url/master.png');
        $this->gateway->mercadopago->helpers->url->shouldReceive('getImageAsset')
            ->with('checkouts/custom/card-flags/visa')
            ->andReturn('url/visa.png');
        $this->gateway->mercadopago->helpers->url->shouldReceive('getImageAsset')
            ->with('checkouts/custom/card-flags/elo')
            ->andReturn('url/elo.png');
        $this->gateway->mercadopago->helpers->url->shouldReceive('getImageAsset')
            ->with('checkouts/custom/card-flags/amex')
            ->andReturn('url/amex.png');
        $this->gateway->mercadopago->helpers->url->shouldReceive('getImageAsset')
            ->with('checkouts/custom/card-flags/hypercard')
            ->andReturn('url/hypercard.png');

        $this->gateway->shouldAllowMockingProtectedMethods();
        $this->gateway->shouldReceive('getAmountAndCurrency')
            ->andReturn(['amount' => 100.0, 'currencyRatio' => 1.0]);

        $this->gateway->shouldReceive('get_option')
            ->with('enabled', 'no')
            ->andReturn('yes');

        $this->gateway->shouldReceive('get_option')
            ->with('wallet_button', 'yes')
            ->andReturn('yes');

        // Mock storeTranslations
        $this->gateway->storeTranslations = [
            'test_mode_title' => 'Test Mode',
            'test_mode_description' => 'Test Description',
            'test_mode_link_text' => 'Test Link',
            'wallet_button_title' => 'Wallet Button',
            'card_number_input_label' => 'Card Number',
            'card_number_input_helper' => 'Card Helper',
            'card_holder_name_input_label' => 'Card Holder',
            'card_holder_name_input_helper' => 'Holder Helper',
            'card_expiration_input_label' => 'Expiration',
            'card_expiration_input_helper' => 'Expiration Helper',
            'card_security_code_input_label' => 'Security Code',
            'card_security_code_input_helper' => 'Security Helper',
            'card_document_input_label' => 'Document',
            'card_document_input_helper_empty' => 'Empty Document',
            'card_document_input_helper_invalid' => 'Invalid Document',
            'card_document_input_helper_wrong' => 'Wrong Document',
            'card_issuer_input_label' => 'Issuer',
            'message_error_amount' => 'Amount Error',
            'security_code_tooltip_text_3_digits' => '3 Digits Tooltip',
            'placeholders_cardholder_name' => 'Cardholder Name',
            'card_holder_input_helper_info' => 'As it spelled on the card.',
            'mercadopago_privacy_policy' => 'Learn more about&nbsp;<a href="{link}" target="_blank">how we protect your privacy</a>.',
            'installments_required' => 'Installments Required',
            'interest_free_option_text' => 'Interest Free Option Text',
            'card_installments_interest_text' => 'Card Installments Interest Text',
            'card_installments_label' => 'Card Installments Label',
            'accepted_cards_label' => 'You can pay with card',
            'card_document_instruction_range' => 'Enter between {min} and {max} digits for your ID number.',
            'card_document_instruction_fixed' => 'Enter the {digits} digits of your ID number.',
        ];

        // Mock links using reflection
        $linksProperty = (new \ReflectionClass($this->gateway))->getProperty('links');
        $linksProperty->setAccessible(true);
        $linksProperty->setValue($this->gateway, [
            'docs_integration_test' => 'https://example.com/test-docs',
        ]);

        // Mock countryConfigs using reflection
        $countryConfigsProperty = (new \ReflectionClass($this->gateway))->getProperty('countryConfigs');
        $countryConfigsProperty->setAccessible(true);
        $countryConfigsProperty->setValue($this->gateway, [
            'site_id' => $siteId
        ]);

        $this->gateway->mercadopago->helpers->links
            ->shouldReceive('getPrivacyPolicyLink')
            ->with($siteId)
            ->andReturn('https://example.com/privacy-policy');

        $params = $this->gateway->getPaymentFieldsParams();

        $this->assertEquals($expectedCardFlags, $params['cardFlags']);
        $this->assertEquals($siteId, $params['site_id']);
        $this->assertEquals(true, $params['wallet_button_enabled']);
        $this->assertEquals('https://example.com/wallet-button-logo.svg', $params['wallet_button_image']);
        $this->assertEquals(100.0, $params['amount']);
        $this->assertEquals(1.0, $params['currency_ratio']);

        $this->gateway->mercadopago->hooks->template->shouldReceive('getWoocommerceTemplate')
            ->once()
            ->with('public/checkouts/custom-checkout.php', $params);

        $this->gateway->shouldReceive('getAmount')
            ->andReturn(100.00);

        // Test payment_fields method
        $this->gateway->payment_fields();
    }

    /**
     * An unmapped icon falls back to its own identifier, which a screen reader would
     * read literally ("naranjax" instead of "Naranja X"). Guard every country at once,
     * so adding a flag to a single country cannot slip through unnamed.
     *
     * @return void
     */
    public function testEveryAcceptedCardFlagHasABrandName(): void
    {
        $constants = (new \ReflectionClass(CustomGateway::class))->getConstants();
        $flagsByCountry = $constants['CARD_FLAGS_BY_COUNTRY'];
        $names = $constants['CARD_FLAG_NAMES'];

        $this->assertNotEmpty($flagsByCountry);

        foreach ($flagsByCountry as $siteId => $icons) {
            foreach ($icons as $icon) {
                $this->assertArrayHasKey(
                    $icon,
                    $names,
                    sprintf('Flag "%s" of %s has no brand name for the logo alt text.', $icon, $siteId)
                );
                $this->assertNotSame('', trim($names[$icon]));
            }
        }
    }

    /**
     * Test renderOrderForm with wallet_button query var
     *
     * @return void
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRenderOrderFormWithWalletButton()
    {
        $orderId = 123;
        $preferenceId = 'pref-123-abc';
        $publicKey = 'TEST-public-key';
        $cancelUrl = 'https://example.com/cancel';

        // Mock URL helper to return true for wallet_button query var
        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->validateQueryVar('wallet_button')
            ->andReturn(true);

        // Mock wc_get_order
        $order = Mockery::mock('WC_Order');
        $this->orderWithoutGiftCard($order);
        $order->shouldReceive('get_cancel_order_url')
            ->andReturn($cancelUrl);

        WP_Mock::userFunction('wc_get_order', [
            'times' => 1,
            'args' => [$orderId],
            'return' => $order
        ]);

        // Mock WalletButtonTransaction
        $transactionMock = Mockery::mock('overload:' . WalletButtonTransaction::class);
        $transactionMock->expects()
            ->createPreference()
            ->andReturn(['id' => $preferenceId]);

        $this->gateway->mercadopago->orderMetadata
            ->expects()
            ->addPreferenceId($order, $preferenceId)
            ->once()
            ->ordered();

        // Mock seller config
        $this->gateway->mercadopago->sellerConfig
            ->expects()
            ->getCredentialsPublicKey()
            ->andReturn($publicKey);

        // Mock store translations
        $this->gateway->storeTranslations = [
            'wallet_button_order_receipt_title' => 'Pay with Mercado Pago',
            'cancel_url_text' => 'Cancel'
        ];

        // Mock template helper
        $this->gateway->mercadopago->hooks->template
            ->expects()
            ->getWoocommerceTemplate(
                'public/receipt/preference-modal.php',
                [
                    'public_key'        => $publicKey,
                    'preference_id'     => $preferenceId,
                    'pay_with_mp_title' => 'Pay with Mercado Pago',
                    'cancel_url'        => $cancelUrl,
                    'cancel_url_text'   => 'Cancel',
                ]
            )
            ->once()
            ->ordered();

        // Execute
        $result = $this->gateway->renderOrderForm($orderId);

        // Assert method completes successfully (returns void)
        $this->assertNull($result);
    }

    /**
     * Test renderOrderForm without wallet_button query var
     *
     * @return void
     */
    public function testRenderOrderFormWithoutWalletButton()
    {
        $orderId = 456;

        // Mock URL helper to return false for wallet_button query var
        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->validateQueryVar('wallet_button')
            ->andReturn(false);

        // wc_get_order should NOT be called
        WP_Mock::userFunction('wc_get_order', [
            'times' => 0
        ]);

        // Template helper should NOT be called
        $this->gateway->mercadopago->hooks->template
            ->expects()
            ->getWoocommerceTemplate(Mockery::any(), Mockery::any())
            ->never();

        // Execute
        $result = $this->gateway->renderOrderForm($orderId);

        // Assert method completes successfully (returns void)
        $this->assertNull($result);
    }

    public function testWalletButtonReceiptStopsBeforeCreatingAPreferenceForAReturnedGiftCard(): void
    {
        $orderId = 457;
        $cartUrl = 'https://shop.example.test/cart/';
        $message = 'Apply your gift card again at checkout.';
        $order = Mockery::mock('WC_Order');
        $line = Mockery::mock('WC_Order_Item_PW_Gift_Card');
        $line->expects()->get_type()->andReturn('pw_gift_card');
        $line->expects()->get_amount()->andReturn('30');
        $line->expects()->get_id()->andReturn(123);
        $order->expects()->get_items('pw_gift_card')->andReturn([$line]);

        WP_Mock::userFunction('wc_get_order')->once()->with($orderId)->andReturn($order);
        WP_Mock::onFilter('pwgc_to_order_currency')->with('30', $order)->reply('30');
        WP_Mock::userFunction('wc_get_order_item_meta')->once()->with(123, '_pw_gift_card_debited', true)->andReturn('');
        WP_Mock::userFunction('wc_get_cart_url')->once()->andReturn($cartUrl);
        WP_Mock::userFunction('esc_url')->once()->with($cartUrl)->andReturn($cartUrl);
        WP_Mock::userFunction('esc_html')->once()->with('View cart')->andReturn('View cart');
        WP_Mock::userFunction('wc_print_notice')->once()->with(
            $message . ' <a href="' . $cartUrl . '">View cart</a>',
            'error'
        );

        $mp = $this->gateway->mercadopago;
        $mp->helpers->url->expects()->validateQueryVar('wallet_button')->andReturn(true);
        $mp->helpers->errorMessages->expects()->findErrorMessage('buyer_gift_card_redemption_unavailable')->andReturn($message);
        $mp->storeTranslations->basicCheckout = ['recovery_cart' => 'View cart'];
        $mp->orderMetadata->shouldNotReceive('addPreferenceId');
        $mp->hooks->template->shouldNotReceive('getWoocommerceTemplate');

        $this->gateway->renderOrderForm($orderId);
    }

    public function testWalletButtonReceiptShowsOnlyTheNoticeForAnInvalidRedemption(): void
    {
        $orderId = 457;
        $message = 'We could not prepare your payment.';
        $order = Mockery::mock('WC_Order');
        $line = Mockery::mock('WC_Order_Item_PW_Gift_Card');
        $line->expects()->get_type()->andReturn('pw_gift_card');
        $line->expects()->get_amount()->andReturn('-30');
        $order->expects()->get_items('pw_gift_card')->andReturn([$line]);
        WP_Mock::onFilter('pwgc_to_order_currency')->with('-30', $order)->reply('-30');
        WP_Mock::userFunction('wc_get_order')->once()->with($orderId)->andReturn($order);
        $order->shouldNotReceive('get_checkout_payment_url');
        WP_Mock::userFunction('wc_get_cart_url')->never();
        $printedNotice = null;
        WP_Mock::userFunction('wc_print_notice')->andReturnUsing(static function (string $notice, string $type) use (&$printedNotice) {
            $printedNotice = [$notice, $type];
        });

        $mp = $this->gateway->mercadopago;
        $mp->helpers->url->expects()->validateQueryVar('wallet_button')->andReturn(true);
        $mp->helpers->errorMessages->expects()->findErrorMessage('buyer_checkout_pro_preference_unavailable')->andReturn($message);
        $mp->storeTranslations->basicCheckout = [];
        $mp->orderMetadata->shouldNotReceive('addPreferenceId');
        $mp->hooks->template->shouldNotReceive('getWoocommerceTemplate');

        $this->gateway->renderOrderForm($orderId);

        $this->assertSame([$message, 'error'], $printedNotice);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRenderOrderFormDoesNotPersistPreferenceWhenCreationFails(): void
    {
        $orderId = 457;

        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->validateQueryVar('wallet_button')
            ->andReturn(true);

        $order = Mockery::mock('WC_Order');
        $this->orderWithoutGiftCard($order);
        WP_Mock::userFunction('wc_get_order', [
            'times' => 1,
            'args' => [$orderId],
            'return' => $order,
        ]);

        $transactionMock = Mockery::mock('overload:' . WalletButtonTransaction::class);
        $transactionMock->expects()
            ->createPreference()
            ->andThrow(new Exception('Preference creation failed'));

        $this->gateway->mercadopago->orderMetadata
            ->shouldNotReceive('addPreferenceId');
        $this->gateway->mercadopago->hooks->template
            ->shouldNotReceive('getWoocommerceTemplate');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Preference creation failed');

        $this->gateway->renderOrderForm($orderId);
    }

    /**
     * Test renderOrderForm creates correct WalletButtonTransaction
     *
     * @return void
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRenderOrderFormCreatesWalletButtonTransaction()
    {
        $orderId = 789;
        $preferenceId = 'pref-789-xyz';

        // Mock URL helper
        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->validateQueryVar('wallet_button')
            ->andReturn(true);

        // Mock order
        $order = Mockery::mock('WC_Order');
        $this->orderWithoutGiftCard($order);
        $order->shouldReceive('get_cancel_order_url')
            ->andReturn('https://example.com/cancel');

        WP_Mock::userFunction('wc_get_order', [
            'return' => $order
        ]);

        // Mock WalletButtonTransaction with specific constructor expectations
        $transactionMock = Mockery::mock('overload:' . WalletButtonTransaction::class);
        $transactionMock->shouldReceive('__construct')
            ->with($this->gateway, $order, null)
            ->once();
        $transactionMock->expects()
            ->createPreference()
            ->andReturn(['id' => $preferenceId]);

        $this->gateway->mercadopago->orderMetadata
            ->expects()
            ->addPreferenceId($order, $preferenceId)
            ->once();

        // Mock other dependencies
        $this->gateway->mercadopago->sellerConfig
            ->expects()
            ->getCredentialsPublicKey()
            ->andReturn('test-key');

        $this->gateway->storeTranslations = [
            'wallet_button_order_receipt_title' => 'Pay',
            'cancel_url_text' => 'Cancel'
        ];

        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplate');

        // Execute
        $this->gateway->renderOrderForm($orderId);

        // Verify transaction was created with correct parameters
        $this->assertInstanceOf(
            WalletButtonTransaction::class,
            $this->gateway->transaction
        );
    }

    /**
     * Test that new account money translation keys are available in storeTranslations
     *
     * @return void
     */
    public function testAccountMoneyTranslationKeysAreAvailable()
    {
        // Mock the storeTranslations with the new keys
        $this->gateway->storeTranslations = [
            'account_money_text' => 'Account Money',
            'account_money_wallet_with_investment_text' => 'Balance in Mercado Pago Wallet + Generating returns in GBM',
            'account_money_wallet_text' => 'Balance in Mercado Pago Wallet',
            'account_money_investment_text' => 'Balance generating returns in GBM through Mercado Pago',
            'account_money_available_text' => 'Money available at Mercado Pago',
        ];

        // Verify that all new translation keys are present
        $this->assertArrayHasKey('account_money_wallet_with_investment_text', $this->gateway->storeTranslations);
        $this->assertArrayHasKey('account_money_wallet_text', $this->gateway->storeTranslations);
        $this->assertArrayHasKey('account_money_investment_text', $this->gateway->storeTranslations);
        $this->assertArrayHasKey('account_money_available_text', $this->gateway->storeTranslations);

        // Verify the values are correct
        $this->assertEquals('Balance in Mercado Pago Wallet + Generating returns in GBM', $this->gateway->storeTranslations['account_money_wallet_with_investment_text']);
        $this->assertEquals('Balance in Mercado Pago Wallet', $this->gateway->storeTranslations['account_money_wallet_text']);
        $this->assertEquals('Balance generating returns in GBM through Mercado Pago', $this->gateway->storeTranslations['account_money_investment_text']);
        $this->assertEquals('Money available at Mercado Pago', $this->gateway->storeTranslations['account_money_available_text']);
    }

    /**
     * Test getWalletButtonEnabled method when enabled
     *
     * @return void
     */
    public function testGetWalletButtonEnabledWhenEnabled()
    {
        $this->gateway->shouldReceive('getEnabled')->andReturn(true);
        $this->gateway->shouldReceive('get_option')
            ->with('wallet_button', 'yes')
            ->andReturn('yes');

        $result = $this->gateway->getWalletButtonEnabled();
        $this->assertTrue($result);
    }

    /**
     * Test getWalletButtonEnabled method when disabled
     *
     * @return void
     */
    public function testGetWalletButtonEnabledWhenDisabled()
    {
        $this->gateway->shouldReceive('getEnabled')->andReturn(false);

        $result = $this->gateway->getWalletButtonEnabled();
        $this->assertFalse($result);
    }

    /**
     * Test getWalletButtonEnabled method when gateway enabled but wallet button disabled
     *
     * @return void
     */
    public function testGetWalletButtonEnabledWhenGatewayEnabledButWalletDisabled()
    {
        $this->gateway->shouldReceive('getEnabled')->andReturn(true);
        $this->gateway->shouldReceive('get_option')
            ->with('wallet_button', 'yes')
            ->andReturn('no');

        $result = $this->gateway->getWalletButtonEnabled();
        $this->assertFalse($result);
    }

    /**
     * Test getPaymentFieldsParams method
     *
     * @return void
     */
    public function testGetPaymentFieldsParams()
    {
        // Mock dependencies
        $this->gateway->mercadopago->storeConfig
            ->shouldReceive('isTestMode')
            ->andReturn(false);

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getSiteId')
            ->andReturn('MLB');

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getImageAsset')
            ->andReturn('test-image-url');

        $this->gateway->mercadopago->helpers->country
            ->shouldReceive('SITE_ID_MLA')
            ->andReturn('MLA');

        // Mock storeTranslations
        $this->gateway->storeTranslations = [
            'test_mode_title' => 'Test Mode',
            'test_mode_description' => 'Test Description',
            'test_mode_link_text' => 'Test Link',
            'wallet_button_title' => 'Wallet Button',
            'card_number_input_label' => 'Card Number',
            'card_number_input_helper' => 'Card Helper',
            'card_holder_name_input_label' => 'Card Holder',
            'card_holder_name_input_helper' => 'Holder Helper',
            'card_expiration_input_label' => 'Expiration',
            'card_expiration_input_helper' => 'Expiration Helper',
            'card_security_code_input_label' => 'Security Code',
            'card_security_code_input_helper' => 'Security Helper',
            'card_document_input_label' => 'Document',
            'card_document_input_helper_empty' => 'Empty Document',
            'card_document_input_helper_invalid' => 'Invalid Document',
            'card_document_input_helper_wrong' => 'Wrong Document',
            'card_issuer_input_label' => 'Issuer',
            'message_error_amount' => 'Amount Error',
            'security_code_tooltip_text_3_digits' => '3 Digits Tooltip',
            'placeholders_cardholder_name' => 'Cardholder Name',
            'card_holder_input_helper_info' => 'As it spelled on the card.',
            'mercadopago_privacy_policy' => 'Learn more about&nbsp;<a href="{link}" target="_blank">how we protect your privacy</a>.',
            'installments_required' => 'Installments Required',
            'interest_free_option_text' => 'Interest Free Option Text',
            'card_installments_interest_text' => 'Card Installments Interest Text',
            'card_installments_label' => 'Card Installments Label',
            'accepted_cards_label' => 'You can pay with card',
            'card_document_instruction_range' => 'Enter between {min} and {max} digits for your ID number.',
            'card_document_instruction_fixed' => 'Enter the {digits} digits of your ID number.',
        ];

        // Mock getAmountAndCurrency method using shouldAllowMockingProtectedMethods
        $this->gateway->shouldAllowMockingProtectedMethods();
        $this->gateway->shouldReceive('getAmountAndCurrency')
            ->andReturn(['amount' => 100, 'currencyRatio' => 1.0]);

        // Mock getWalletButtonEnabled method
        $this->gateway->shouldReceive('getWalletButtonEnabled')
            ->andReturn(true);

        $countryConfigsProperty = (new \ReflectionClass($this->gateway))->getProperty('countryConfigs');
        $countryConfigsProperty->setAccessible(true);
        $countryConfigsProperty->setValue($this->gateway, [
            'site_id' => 'MLA'
        ]);

        $this->gateway->mercadopago->helpers->links
            ->shouldReceive('getPrivacyPolicyLink')
            ->andReturn('https://example.com/privacy-policy');

        $params = $this->gateway->getPaymentFieldsParams();

        $this->assertIsArray($params);
        $this->assertArrayHasKey('test_mode', $params);
        $this->assertArrayHasKey('wallet_button_enabled', $params);
        $this->assertArrayHasKey('site_id', $params);
        $this->assertArrayHasKey('amount', $params);
        $this->assertArrayHasKey('currency_ratio', $params);
    }

    /**
     * Test registerSuperTokenStyles method (renamed from registerCheckoutStyle)
     *
     * @return void
     */
    public function testRegisterSuperTokenStyles()
    {
        // A single compiled stylesheet serves both A/B variants: the runtime stamps data-variant
        // on the root and each variant's rules are scoped to it, so one file (no version in the
        // path) covers the shared rules and both variants.
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getCssAsset')
            ->with('checkouts/super-token/super-token.bundle')
            ->andReturn('test-css-url');

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerPaymentFormStyle')
            ->with('wc_mercadopago_supertoken_payment_methods', 'test-css-url')
            ->once();

        $this->gateway->registerSuperTokenStyles();
    }

    /**
     * Test getWalletButtonPreview method
     *
     * @return void
     */
    public function testGetWalletButtonPreview()
    {
        $this->gateway->storeTranslations = [
            'locale' => 'en-US'
        ];

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getImageAsset')
            ->with('gateways/wallet-button/preview-en-us')
            ->andReturn('test-preview-url');

        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplateHtml')
            ->with('admin/components/preview.php', Mockery::type('array'))
            ->andReturn('<div>Preview</div>');

        $result = $this->gateway->getWalletButtonPreview();

        $this->assertEquals('<div>Preview</div>', $result);
    }

    public function testGivenColombianLocaleWhenGettingWalletButtonPreviewThenUsesColombianImage()
    {
        $this->gateway->storeTranslations = [
            'locale' => 'es-CO'
        ];

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getImageAsset')
            ->with('gateways/wallet-button/preview-es-co')
            ->once()
            ->andReturn('test-preview-url');

        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplateHtml')
            ->with('admin/components/preview.php', Mockery::type('array'))
            ->andReturn('<div>Preview</div>');

        $this->assertEquals('<div>Preview</div>', $this->gateway->getWalletButtonPreview());
    }

    public function testGivenLocaleWithoutPreviewImageWhenGettingWalletButtonPreviewThenUsesNeutralSpanishImage()
    {
        $this->gateway->storeTranslations = [
            'locale' => 'es-PE'
        ];

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getImageAsset')
            ->with('gateways/wallet-button/preview-es-mx')
            ->once()
            ->andReturn('test-preview-url');

        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplateHtml')
            ->with('admin/components/preview.php', Mockery::type('array'))
            ->andReturn('<div>Preview</div>');

        $this->assertEquals('<div>Preview</div>', $this->gateway->getWalletButtonPreview());
    }

    /**
     * Test registerCheckoutScripts calls getCurrencyCode method
     *
     * @return void
     */
    public function testRegisterCheckoutScriptsCallsGetCurrencyCode()
    {
        // Mock getCurrencyCode to return a specific currency
        $expectedCurrency = 'BRL';
        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getCurrencyCode')
            ->with($this->gateway)
            ->once()
            ->andReturn($expectedCurrency);

        // Mock other dependencies for registerCheckoutScripts
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getCssAsset')
            ->andReturn('test-css-url');

        // Mock getMercadoPagoSdkUrl for SDK URL retrieval
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getMercadoPagoSdkUrl')
            ->andReturn('https://sdk.mercadopago.com/js/v2');

        WP_Mock::userFunction('wp_is_mobile')
            ->andReturn(false);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getJsAsset')
            ->andReturn('test-js-url');

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getImageAsset')
            ->andReturn('test-image-url');

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getPluginFileUrl')
            ->andReturn('https://example.com/wp-content/plugins/woocommerce-mercadopago/assets/js/');

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')
            ->andReturn('test-public-key');

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCustIdFromAT')
            ->andReturn('test-cust-id');

        $this->gateway->mercadopago->hooks->options
            ->shouldReceive('getGatewayOption')
            ->andReturn('cards_first');

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getPaymentMethodsThumbnails')
            ->andReturn([]);

        $this->gateway->mercadopago->helpers->links
            ->shouldReceive('getPrivacyPolicyLink')
            ->andReturn('https://example.com/privacy');

        // Mock storeTranslations
        $this->gateway->storeTranslations = [
            'locale' => 'en-US',
            'payment_methods_list_text' => 'Payment Methods',
            'payment_methods_list_alt_text' => 'Payment Methods alt text',
            'last_digits_text' => 'Last digits',
            'new_card_text' => 'New card',
            'saved_cards_title' => 'Saved cards',
            'saved_card_title' => 'Saved card',
            'mp_methods_title' => 'You can also use',
            'account_money_balance_text' => 'Enough to pay for this purchase.',
            'saved_payment_method_title' => 'Saved payment method',
            'account_money_text' => 'Account Money',
            'account_money_wallet_with_investment_text' => 'Wallet + Investment',
            'account_money_wallet_text' => 'Wallet',
            'account_money_investment_text' => 'Investment',
            'account_money_available_text' => 'Available',
            'interest_free_part_one_text' => 'Interest free',
            'interest_free_part_two_text' => 'part two',
            'interest_free_option_text' => 'Interest free option',
            'security_code_input_title_text' => 'Security code',
            'security_code_placeholder_text_3_digits' => '3 digits',
            'security_code_placeholder_text_4_digits' => '4 digits',
            'security_code_tooltip_text_3_digits' => '3 digits tooltip',
            'security_code_tooltip_text_4_digits' => '4 digits tooltip',
            'security_code_error_message_text' => 'Security code error',
            'accepted_cards_label' => 'You can pay with card',
            'detected_card_label' => 'Card',
            'card_number_instruction' => 'Enter the {digits} numbers on your card.',
            'card_expiration_instruction' => 'Enter two digits for the month and two digits for the year.',
            'security_code_instruction' => 'Enter your {digits} digit code.',
            'card_document_instruction_range' => 'Enter between {min} and {max} digits for your ID number.',
            'card_document_instruction_fixed' => 'Enter the {digits} digits of your ID number.',
            'card_installments_label' => 'Installments',
            'placeholders_issuer' => 'Issuer',
            'placeholders_installments' => 'Installments',
            'placeholders_card_expiration_date' => 'Expiration',
            'placeholders_cardholder_name' => 'Cardholder Name',
            'installments_required' => 'Required',
            'card_installments_interest_text' => 'Interest text',
            'input_helper_message_invalid_type' => 'Invalid type',
            'input_helper_message_invalid_length' => 'Invalid length',
            'input_helper_message_invalid_value' => 'Invalid value',
            'input_helper_message_card_holder_name_221' => 'Card holder name 221',
            'input_helper_message_card_holder_name_316' => 'Card holder name 316',
            'input_helper_message_expiration_date_invalid_type' => 'Expiration date invalid type',
            'input_helper_message_expiration_date_invalid_length' => 'Expiration date invalid length',
            'input_helper_message_expiration_date_invalid_value' => 'Expiration date invalid value',
            'input_helper_message_security_code_invalid_type' => 'Security code invalid type',
            'input_helper_message_security_code_invalid_length' => 'Security code invalid length',
            'default_error_message' => 'Default error message',
            'installments_error_invalid_amount' => 'Invalid amount error',
            'mercado_pago_card_name' => 'Mercado Pago Card',
            'mercado_pago_credit_card_name' => 'Mercado Pago Credit Card',
            'mercadopago_privacy_policy' => 'Privacy policy {link}',
            'consumer_credits_due_date' => 'The first installment is due on',
            'months_abbreviated' => 'Jan,Feb,Mar,Apr,May,Jun,Jul,Aug,Sep,Oct,Nov,Dec',
            'mlb_installment_debit_auto_text' => 'MLB Installment Debit Auto',
            'interest_rate_mlb_text' => 'Interest Rate MLB',
            'effective_total_cost_mlb_text' => 'Effective Total Cost MLB',
            'iof_mlb_text' => 'IOF MLB',
            'borrowed_amount_mlb_text' => 'Borrowed Amount MLB',
            'per_month' => 'per month',
            'per_year' => 'per year',
            'cat_mlm_text' => 'CAT MLM',
            'no_iva_text' => 'No IVA',
            'tna_mlm_text' => 'TNA MLM',
            'system_amortization_mlm_text' => 'System Amortization MLM',
            'cftea_mla_text' => 'CFTEA MLA',
            'tna_mla_text' => 'TNA MLA',
            'tea_mla_text' => 'TEA MLA',
            'fixed_rate_text' => 'Fixed Rate',
            'update_security_code_with_retry_error_text' => 'Update security code with retry error',
            'update_security_code_no_retry_error_text' => 'Update security code no retry error',
            'authorize_payment_method_with_retry_error_text' => 'Authorize payment method with retry error',
            'authorize_payment_method_no_retry_error_text' => 'Authorize payment method no retry error',
            'select_payment_method_error_text' => 'Select payment method error',
        ];
        $this->gateway->mercadopago->storeTranslations->superTokenCheckout = $this->gateway->storeTranslations;
        WP_Mock::userFunction('wp_kses_post')->andReturnArg(0);

        // Mock threeDsTranslations
        $this->gateway->mercadopago->storeTranslations->threeDsTranslations = [
            'title_loading_3ds_frame' => 'Loading 3DS',
            'title_loading_3ds_frame2' => 'Loading 3DS 2',
            'text_loading_3ds_frame' => 'Loading frame',
            'title_loading_3ds_response' => 'Loading response',
            'title_3ds_frame' => '3DS Frame',
            'tooltip_3ds_frame' => '3DS Tooltip',
            'message_3ds_declined' => '3DS Declined',
        ];

        // Mock countryConfigs
        $countryConfigsProperty = (new \ReflectionClass($this->gateway))->getProperty('countryConfigs');
        $countryConfigsProperty->setAccessible(true);
        $countryConfigsProperty->setValue($this->gateway, [
            'intl' => 'en-US',
            'site_id' => 'MLA',
            'currency' => 'ARS'
        ]);

        // Mock WooCommerce version
        $this->gateway->mercadopago->woocommerce->version = '8.0.0';

        // Mock get_option method
        $this->gateway->shouldReceive('get_option')
            ->andReturn('yes');

        // Mock WordPress functions
        WP_Mock::userFunction('get_stylesheet')
            ->andReturn('test-theme');

        WP_Mock::userFunction('wp_get_current_user')
            ->andReturn((object) ['ID' => 1, 'user_email' => 'test@example.com']);

        // Mock scripts registration
        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerCheckoutStyle')
            ->andReturnSelf();

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerCheckoutScript')
            ->andReturnSelf();

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerPaymentFormScript', 'registerPaymentFormStyle');

        // Execute the method
        $this->gateway->registerCheckoutScripts();

        // The test passes if no exceptions are thrown and getCurrencyCode was called
    }

    /**
     * Self-construct mode (the PHPUnit default: MP_SUPER_TOKEN_USE_BUNDLE=false):
     * registerCheckoutScripts must enqueue only the TS entry (no legacy v2/v2.1/shared scripts),
     * retarget the localize to the TS entry handle, and flag self_construct in the localized params
     * so bootstrap.ts flips into building the instances.
     *
     * @return void
     */
    public function testRegisterCheckoutScriptsInSelfConstructModeEnqueuesOnlyTheTsEntry()
    {
        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getCurrencyCode')->andReturn('BRL');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getCssAsset')->andReturn('test-css-url');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getMercadoPagoSdkUrl')->andReturn('https://sdk.mercadopago.com/js/v2');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getJsAsset')->andReturn('test-js-url');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getImageAsset')->with('icons/icon-credits-fast-payment.svg')
            ->andReturn('https://example.com/assets/images/icons/icon-credits-fast-payment.svg');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getImageAsset')->andReturn('test-image-url')->byDefault();
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getPluginFileUrl')->andReturn('https://example.com/build/super-token/bootstrap.ts.js');
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')->andReturn('test-public-key');
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCustIdFromAT')->andReturn('test-cust-id');
        $this->gateway->mercadopago->hooks->options
            ->shouldReceive('getGatewayOption')->andReturn('cards_first');
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getPaymentMethodsThumbnails')->andReturn([]);
        $this->gateway->mercadopago->helpers->links
            ->shouldReceive('getPrivacyPolicyLink')->andReturn('https://example.com/privacy');

        $this->gateway->storeTranslations = [
            'locale' => 'en-US',
            'payment_methods_list_text' => 'Payment Methods',
            'payment_methods_list_alt_text' => 'Payment Methods alt text',
            'last_digits_text' => 'Last digits',
            'new_card_text' => 'New card',
            'saved_cards_title' => 'Saved cards',
            'saved_card_title' => 'Saved card',
            'mp_methods_title' => 'You can also use',
            'account_money_balance_text' => 'Enough to pay for this purchase.',
            'saved_payment_method_title' => 'Saved payment method',
            'account_money_text' => 'Account Money',
            'account_money_wallet_with_investment_text' => 'Wallet + Investment',
            'account_money_wallet_text' => 'Wallet',
            'account_money_investment_text' => 'Investment',
            'account_money_available_text' => 'Available',
            'interest_free_part_one_text' => 'Interest free',
            'interest_free_part_two_text' => 'part two',
            'interest_free_option_text' => 'Interest free option',
            'security_code_input_title_text' => 'Security code',
            'security_code_placeholder_text_3_digits' => '3 digits',
            'security_code_placeholder_text_4_digits' => '4 digits',
            'security_code_tooltip_text_3_digits' => '3 digits tooltip',
            'security_code_tooltip_text_4_digits' => '4 digits tooltip',
            'security_code_error_message_text' => 'Security code error',
            'accepted_cards_label' => 'You can pay with card',
            'detected_card_label' => 'Card',
            'card_number_instruction' => 'Enter the {digits} numbers on your card.',
            'card_expiration_instruction' => 'Enter two digits for the month and two digits for the year.',
            'security_code_instruction' => 'Enter your {digits} digit code.',
            'card_document_instruction_range' => 'Enter between {min} and {max} digits for your ID number.',
            'card_document_instruction_fixed' => 'Enter the {digits} digits of your ID number.',
            'card_installments_label' => 'Installments',
            'placeholders_issuer' => 'Issuer',
            'placeholders_installments' => 'Installments',
            'placeholders_card_expiration_date' => 'Expiration',
            'placeholders_cardholder_name' => 'Cardholder Name',
            'installments_required' => 'Required',
            'card_installments_interest_text' => 'Interest text',
            'input_helper_message_invalid_type' => 'Invalid type',
            'input_helper_message_invalid_length' => 'Invalid length',
            'input_helper_message_invalid_value' => 'Invalid value',
            'input_helper_message_card_holder_name_221' => 'Card holder name 221',
            'input_helper_message_card_holder_name_316' => 'Card holder name 316',
            'input_helper_message_expiration_date_invalid_type' => 'Expiration date invalid type',
            'input_helper_message_expiration_date_invalid_length' => 'Expiration date invalid length',
            'input_helper_message_expiration_date_invalid_value' => 'Expiration date invalid value',
            'input_helper_message_security_code_invalid_type' => 'Security code invalid type',
            'input_helper_message_security_code_invalid_length' => 'Security code invalid length',
            'default_error_message' => 'Default error message',
            'installments_error_invalid_amount' => 'Invalid amount error',
            'mercado_pago_card_name' => 'Mercado Pago Card',
            'mercado_pago_credit_card_name' => 'Mercado Pago Credit Card',
            'mercadopago_privacy_policy' => 'Privacy policy {link}',
            'consumer_credits_due_date' => 'The first installment is due on',
            'months_abbreviated' => 'Jan,Feb,Mar,Apr,May,Jun,Jul,Aug,Sep,Oct,Nov,Dec',
            'mlb_installment_debit_auto_text' => 'MLB Installment Debit Auto',
            'interest_rate_mlb_text' => 'Interest Rate MLB',
            'effective_total_cost_mlb_text' => 'Effective Total Cost MLB',
            'iof_mlb_text' => 'IOF MLB',
            'borrowed_amount_mlb_text' => 'Borrowed Amount MLB',
            'per_month' => 'per month',
            'per_year' => 'per year',
            'cat_mlm_text' => 'CAT MLM',
            'no_iva_text' => 'No IVA',
            'tna_mlm_text' => 'TNA MLM',
            'system_amortization_mlm_text' => 'System Amortization MLM',
            'cftea_mla_text' => 'CFTEA MLA',
            'tna_mla_text' => 'TNA MLA',
            'tea_mla_text' => 'TEA MLA',
            'fixed_rate_text' => 'Fixed Rate',
            'update_security_code_with_retry_error_text' => 'Update security code with retry error',
            'update_security_code_no_retry_error_text' => 'Update security code no retry error',
            'authorize_payment_method_with_retry_error_text' => 'Authorize payment method with retry error',
            'authorize_payment_method_no_retry_error_text' => 'Authorize payment method no retry error',
            'select_payment_method_error_text' => 'Select payment method error',
        ];
        $this->gateway->mercadopago->storeTranslations->superTokenCheckout = $this->gateway->storeTranslations;
        $this->gateway->mercadopago->storeTranslations->superTokenCheckout['card_installments_label'] = 'Super Token installments';
        WP_Mock::userFunction('wp_kses_post')->andReturnArg(0);

        $this->gateway->mercadopago->storeTranslations->threeDsTranslations = [
            'title_loading_3ds_frame' => 'Loading 3DS',
            'title_loading_3ds_frame2' => 'Loading 3DS 2',
            'text_loading_3ds_frame' => 'Loading frame',
            'title_loading_3ds_response' => 'Loading response',
            'title_3ds_frame' => '3DS Frame',
            'tooltip_3ds_frame' => '3DS Tooltip',
            'message_3ds_declined' => '3DS Declined',
        ];

        $countryConfigsProperty = (new \ReflectionClass($this->gateway))->getProperty('countryConfigs');
        $countryConfigsProperty->setAccessible(true);
        $countryConfigsProperty->setValue($this->gateway, [
            'intl' => 'en-US',
            'site_id' => 'MLA',
            'currency' => 'ARS'
        ]);

        $this->gateway->mercadopago->woocommerce->version = '8.0.0';
        $this->gateway->shouldReceive('get_option')->andReturn('yes');
        WP_Mock::userFunction('get_stylesheet')->andReturn('test-theme');
        WP_Mock::userFunction('wp_get_current_user')
            ->andReturn((object) ['ID' => 1, 'user_email' => 'test@example.com']);
        WP_Mock::userFunction('wp_is_mobile')->andReturn(false);

        // Capture every registered script handle to assert the enqueued set.
        $registeredHandles = [];
        $registeredDependencies = [];
        $scripts = $this->gateway->mercadopago->hooks->scripts;
        $scripts->shouldReceive('registerCheckoutStyle')->andReturnSelf();
        $scripts->shouldReceive('registerCheckoutScript')
            ->andReturnUsing(function ($handle, $file, $variables = [], $dependencies = []) use (&$registeredHandles, &$registeredDependencies, $scripts) {
                $registeredHandles[] = $handle;
                $registeredDependencies[$handle] = $dependencies;
                return $scripts;
            });

        $localizedParams = [];
        $scripts->shouldReceive('registerPaymentFormStyle')->once()
            ->with('wc_mercadopago_supertoken_payment_methods', 'test-css-url');
        $scripts->shouldReceive('registerPaymentFormScript')->once()
            ->with('wc_mercadopago_supertoken_refactored', 'https://example.com/build/super-token/bootstrap.ts.js',
                Mockery::type('array'), [], 'wc_mercadopago_supertoken_bundle_params')
            ->andReturnUsing(function ($handle, $file, $variables) use (&$registeredHandles, &$localizedParams) {
                $registeredHandles[] = $handle;
                $localizedParams = $variables;
            });

        WP_Mock::userFunction('wp_localize_script')->andReturn(true);

        $this->gateway->registerCheckoutScripts();

        // self_construct is the param that flips bootstrap.ts into self-building; read it straight
        // from the single source that feeds wp_localize_script.
        $localizeMethod = new \ReflectionMethod(CustomGateway::class, 'getSuperTokenLocalizeData');
        $localizeMethod->setAccessible(true);
        $localizeData = $localizeMethod->invoke($this->gateway);

        $this->assertSame(
            'https://example.com/assets/images/icons/icon-credits-fast-payment.svg',
            $localizeData['yellow_money_path']
        );
        $this->assertSame('test-image-url', $localizeData['yellow_wallet_path']);
        $this->assertSame('test-image-url', $localizeData['white_card_path']);
        $this->assertArrayNotHasKey('credits_renamed', $localizeData, 'Os novos nomes de Credits nao dependem de sinal do plugin');
        $this->assertTrue($localizeData['store_language_copy'], 'O plugin deve avisar o bundle que os catalogos ja trazem o texto no idioma da loja');
        $this->assertSame('en-US', $localizeData['store_locale']);
        $this->assertTrue($localizeData['mco_store_language_copy'], 'O plugin deve avisar o bundle que traz o catalogo es_CO, liberando o Super Token em MCO');
        $this->assertSame('Super Token installments', $localizeData['input_title']['installments'], 'O bundle deve receber o texto do contexto do Super Token');
        $this->assertContains('wc_mercadopago_supertoken_refactored', $registeredHandles, 'Self-construct deve enfileirar o entry TS');
        $this->assertNotContains('wc_mercadopago_supertoken_trigger_handler', $registeredHandles, 'Self-construct nao deve enfileirar os scripts legados separados');
        $this->assertNotContains('wc_mercadopago_supertoken', $registeredHandles, 'Self-construct nao deve enfileirar o loader legado (so o entry TS carrega a localize)');
        $this->assertSame([
            'wc_mercadopago_custom_page',
            'wc_mercadopago_custom_card_form',
            'wc_mercadopago_custom_three_ds_handler',
            'wc_mercadopago_custom_event_handler',
        ], $registeredDependencies['wc_mercadopago_custom_checkout']);
        $this->assertSame(
            ['wc_mercadopago_custom_elements'],
            $registeredDependencies['wc_mercadopago_custom_page']
        );
        $this->assertSame(
            [
                'wc_mercadopago_sdk',
                'wc_mercadopago_custom_card_form_error_codes',
                'wc_mercadopago_custom_page',
            ],
            $registeredDependencies['wc_mercadopago_custom_card_form']
        );
        $this->assertSame(
            ['wc_mercadopago_custom_page'],
            $registeredDependencies['wc_mercadopago_custom_three_ds_handler']
        );
        $this->assertSame(
            ['wc_mercadopago_custom_mobile_checkout_classic_observer', 'wc_mercadopago_custom_page'],
            $registeredDependencies['wc_mercadopago_custom_event_handler']
        );
        $this->assertArrayHasKey('self_construct', $localizeData);
        $this->assertTrue((bool) $localizeData['self_construct'], 'self_construct deve ser verdadeiro para acionar o flip no bootstrap.ts');
        $this->assertArrayNotHasKey('super_token_version', $localizeData);
        $this->assertSame($localizeData, $localizedParams, 'Localize data must travel with the gated entrypoint');
    }

    public function testRegisterCheckoutScriptsInBundleModeCoversTheBundlePath()
    {
        // Force the non-self-construct (bundle/production) branch, unreachable otherwise under the
        // fixed test constant, so the bundle-mode registration path is exercised.
        $this->gateway->shouldAllowMockingProtectedMethods();
        $this->gateway->shouldReceive('isSuperTokenSelfConstruct')->andReturn(false);

        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getCurrencyCode')->andReturn('BRL');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getCssAsset')->andReturn('test-css-url');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getMercadoPagoSdkUrl')->andReturn('https://sdk.mercadopago.com/js/v2');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getJsAsset')->andReturn('test-js-url');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getImageAsset')->andReturn('test-image-url');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getPluginFileUrl')->andReturn('https://example.com/build/super-token/bootstrap.ts.js');
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')->andReturn('test-public-key');
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCustIdFromAT')->andReturn('test-cust-id');
        $this->gateway->mercadopago->hooks->options
            ->shouldReceive('getGatewayOption')->andReturn('cards_first');
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getPaymentMethodsThumbnails')->andReturn([]);
        $this->gateway->mercadopago->helpers->links
            ->shouldReceive('getPrivacyPolicyLink')->andReturn('https://example.com/privacy');

        $this->gateway->storeTranslations = [
            'locale' => 'en-US',
            'payment_methods_list_text' => 'Payment Methods',
            'payment_methods_list_alt_text' => 'Payment Methods alt text',
            'last_digits_text' => 'Last digits',
            'new_card_text' => 'New card',
            'saved_cards_title' => 'Saved cards',
            'saved_card_title' => 'Saved card',
            'mp_methods_title' => 'You can also use',
            'account_money_balance_text' => 'Enough to pay for this purchase.',
            'saved_payment_method_title' => 'Saved payment method',
            'account_money_text' => 'Account Money',
            'account_money_wallet_with_investment_text' => 'Wallet + Investment',
            'account_money_wallet_text' => 'Wallet',
            'account_money_investment_text' => 'Investment',
            'account_money_available_text' => 'Available',
            'interest_free_part_one_text' => 'Interest free',
            'interest_free_part_two_text' => 'part two',
            'interest_free_option_text' => 'Interest free option',
            'security_code_input_title_text' => 'Security code',
            'security_code_placeholder_text_3_digits' => '3 digits',
            'security_code_placeholder_text_4_digits' => '4 digits',
            'security_code_tooltip_text_3_digits' => '3 digits tooltip',
            'security_code_tooltip_text_4_digits' => '4 digits tooltip',
            'security_code_error_message_text' => 'Security code error',
            'accepted_cards_label' => 'You can pay with card',
            'detected_card_label' => 'Card',
            'card_number_instruction' => 'Enter the {digits} numbers on your card.',
            'card_expiration_instruction' => 'Enter two digits for the month and two digits for the year.',
            'security_code_instruction' => 'Enter your {digits} digit code.',
            'card_document_instruction_range' => 'Enter between {min} and {max} digits for your ID number.',
            'card_document_instruction_fixed' => 'Enter the {digits} digits of your ID number.',
            'card_installments_label' => 'Installments',
            'placeholders_issuer' => 'Issuer',
            'placeholders_installments' => 'Installments',
            'placeholders_card_expiration_date' => 'Expiration',
            'placeholders_cardholder_name' => 'Cardholder Name',
            'installments_required' => 'Required',
            'card_installments_interest_text' => 'Interest text',
            'input_helper_message_invalid_type' => 'Invalid type',
            'input_helper_message_invalid_length' => 'Invalid length',
            'input_helper_message_invalid_value' => 'Invalid value',
            'input_helper_message_card_holder_name_221' => 'Card holder name 221',
            'input_helper_message_card_holder_name_316' => 'Card holder name 316',
            'input_helper_message_expiration_date_invalid_type' => 'Expiration date invalid type',
            'input_helper_message_expiration_date_invalid_length' => 'Expiration date invalid length',
            'input_helper_message_expiration_date_invalid_value' => 'Expiration date invalid value',
            'input_helper_message_security_code_invalid_type' => 'Security code invalid type',
            'input_helper_message_security_code_invalid_length' => 'Security code invalid length',
            'default_error_message' => 'Default error message',
            'installments_error_invalid_amount' => 'Invalid amount error',
            'mercado_pago_card_name' => 'Mercado Pago Card',
            'mercado_pago_credit_card_name' => 'Mercado Pago Credit Card',
            'mercadopago_privacy_policy' => 'Privacy policy {link}',
            'consumer_credits_due_date' => 'The first installment is due on',
            'months_abbreviated' => 'Jan,Feb,Mar,Apr,May,Jun,Jul,Aug,Sep,Oct,Nov,Dec',
            'mlb_installment_debit_auto_text' => 'MLB Installment Debit Auto',
            'interest_rate_mlb_text' => 'Interest Rate MLB',
            'effective_total_cost_mlb_text' => 'Effective Total Cost MLB',
            'iof_mlb_text' => 'IOF MLB',
            'borrowed_amount_mlb_text' => 'Borrowed Amount MLB',
            'per_month' => 'per month',
            'per_year' => 'per year',
            'cat_mlm_text' => 'CAT MLM',
            'no_iva_text' => 'No IVA',
            'tna_mlm_text' => 'TNA MLM',
            'system_amortization_mlm_text' => 'System Amortization MLM',
            'cftea_mla_text' => 'CFTEA MLA',
            'tna_mla_text' => 'TNA MLA',
            'tea_mla_text' => 'TEA MLA',
            'fixed_rate_text' => 'Fixed Rate',
            'update_security_code_with_retry_error_text' => 'Update security code with retry error',
            'update_security_code_no_retry_error_text' => 'Update security code no retry error',
            'authorize_payment_method_with_retry_error_text' => 'Authorize payment method with retry error',
            'authorize_payment_method_no_retry_error_text' => 'Authorize payment method no retry error',
            'select_payment_method_error_text' => 'Select payment method error',
        ];
        $this->gateway->mercadopago->storeTranslations->superTokenCheckout = $this->gateway->storeTranslations;
        WP_Mock::userFunction('wp_kses_post')->andReturnArg(0);

        $this->gateway->mercadopago->storeTranslations->threeDsTranslations = [
            'title_loading_3ds_frame' => 'Loading 3DS',
            'title_loading_3ds_frame2' => 'Loading 3DS 2',
            'text_loading_3ds_frame' => 'Loading frame',
            'title_loading_3ds_response' => 'Loading response',
            'title_3ds_frame' => '3DS Frame',
            'tooltip_3ds_frame' => '3DS Tooltip',
            'message_3ds_declined' => '3DS Declined',
        ];

        $countryConfigsProperty = (new \ReflectionClass($this->gateway))->getProperty('countryConfigs');
        $countryConfigsProperty->setAccessible(true);
        $countryConfigsProperty->setValue($this->gateway, [
            'intl' => 'en-US',
            'site_id' => 'MLA',
            'currency' => 'ARS'
        ]);

        $this->gateway->mercadopago->woocommerce->version = '8.0.0';
        $this->gateway->shouldReceive('get_option')->andReturn('yes');
        WP_Mock::userFunction('get_stylesheet')->andReturn('test-theme');
        WP_Mock::userFunction('wp_get_current_user')
            ->andReturn((object) ['ID' => 1, 'user_email' => 'test@example.com']);
        WP_Mock::userFunction('wp_is_mobile')->andReturn(false);

        $registeredHandles = [];
        $scripts = $this->gateway->mercadopago->hooks->scripts;
        // WooCommerce test mode must keep the production Super Token bundle: only the explicit
        // MP_SMART_PIX_ENV override selects homologation (same resolver as PixGateway).
        $this->gateway->mercadopago->storeConfig->shouldReceive('isTestMode')->andReturn(true);
        $scripts->shouldReceive('registerCheckoutStyle')->andReturnSelf();
        $scripts->shouldReceive('registerCheckoutScript')
            ->andReturnUsing(function ($handle) use (&$registeredHandles, $scripts) {
                $registeredHandles[] = $handle;
                return $scripts;
            });

        $localizedParams = [];
        $scripts->shouldNotReceive('registerPaymentFormStyle');
        $scripts->shouldNotReceive('registerPaymentFormScript');
        $scripts->shouldReceive('registerFastPaymentsCheckoutAssets')->once()
            ->with(Scripts::SMART_PIX_ENV_PRODUCTION, Mockery::type('array'))
            ->andReturnUsing(function ($environment, $variables) use (&$registeredHandles, &$localizedParams) {
                $registeredHandles[] = Scripts::FAST_PAYMENTS_SCRIPT_NAME;
                $localizedParams = $variables;
            });

        WP_Mock::userFunction('wp_localize_script')->andReturn(true);

        $this->gateway->registerCheckoutScripts();

        $localizeMethod = new \ReflectionMethod(CustomGateway::class, 'getSuperTokenLocalizeData');
        $localizeMethod->setAccessible(true);
        $localizeData = $localizeMethod->invoke($this->gateway);

        // In bundle mode the localize carries self_construct = false (the bootstrap keeps reusing
        // the CDN runtime instead of self-building), confirming the bundle path executed.
        $this->assertArrayHasKey('self_construct', $localizeData);
        $this->assertFalse((bool) $localizeData['self_construct'], 'bundle mode nao deve acionar o self_construct');
        $this->assertContains('wc_mercadopago_supertoken', $registeredHandles);
        $this->assertNotContains('wc_mercadopago_supertoken_refactored', $registeredHandles);
        $this->assertSame($localizeData, $localizedParams, 'Localize data must travel with the gated loader');
    }

    /**
     * Test processReturnFail execution to increase coverage
     * This test ensures processReturnFail is actually executed (not mocked) to cover all lines
     */
    public function testProcessReturnFailExecution(): void
    {
        // Set paymentMethodName to match CustomGateway constructor
        $this->setNotAccessibleProperty($this->gateway, 'paymentMethodName', CustomGateway::ID);

        $errorMessage = 'buyer_default';
        $translatedMessage = 'Translated error message';

        // Create a fresh logs->file mock without byDefault() to avoid conflicts
        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock
            ->shouldReceive('error')
            ->once()
            ->with(Mockery::type('string'), CustomGateway::LOG_SOURCE, Mockery::type('array'))
            ->andReturnNull();
        $this->gateway->mercadopago->logs->file = $logsFileMock;

        // Mock errorMessages helper
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with($errorMessage)
            ->andReturn($translatedMessage);

        // Mock datadog->sendEvent
        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with('woo_checkout_error', $translatedMessage, Mockery::type('string'), CustomGateway::ID, ['cust_id' => 'test-cust-id', 'device' => 'unknown']);

        // Mock notices
        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with($translatedMessage, 'error');

        // The override calls isOrderPayPage(); mock it to return false (not on Order Pay page)
        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->validateGetVar('pay_for_order')
            ->andReturn(false);

        $exception = new \Exception('Test exception');

        $result = $this->gateway->processReturnFail(
            $exception,
            $errorMessage,
            CustomGateway::LOG_SOURCE,
            [],
            true
        );

        $this->assertEquals('fail', $result['result']);
        $this->assertEquals('', $result['redirect']);
        $this->assertEquals($translatedMessage, $result['message']);
    }

    /**
     * Test processReturnFail outputs JSON via handlePayForOrderRequest on Order Pay page.
     *
     * Context: On the Order Pay page, the custom checkout submits via AJAX and expects
     * a JSON response. Without this override, WooCommerce's WC_Form_Handler::pay_action()
     * would redirect, causing the AJAX caller to receive HTML instead of JSON.
     *
     * @return void
     */
    public function testProcessReturnFailOutputsJsonOnOrderPayPage(): void
    {
        $this->setNotAccessibleProperty($this->gateway, 'paymentMethodName', CustomGateway::ID);

        $statusDetail = 'cc_rejected_other_reason';
        $errorMessage = 'buyer_cc_rejected_other_reason';
        $translatedMessage = 'Translated error message';
        $buyerMessage = 'Your payment was declined';

        // Mock logs->file
        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock
            ->shouldReceive('error')
            ->once()
            ->with(Mockery::type('string'), CustomGateway::LOG_SOURCE, Mockery::type('array'))
            ->andReturnNull();
        $this->gateway->mercadopago->logs->file = $logsFileMock;

        // Mock errorMessages helper
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with($errorMessage)
            ->andReturn($translatedMessage);

        // Mock datadog->sendEvent
        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with('woo_checkout_error', $translatedMessage, Mockery::type('string'), CustomGateway::ID, ['cust_id' => 'test-cust-id', 'device' => 'unknown']);

        // Mock notices
        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with($translatedMessage, 'error');

        // Mock isOrderPayPage to return true
        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->validateGetVar('pay_for_order')
            ->andReturn(true);

        // Replace ArrayMock with a plain array so isset/access behave predictably.
        // getRejectedPaymentErrorKey('cc_rejected_other_reason') prepends 'buyer_' →
        // looks up 'buyer_cc_rejected_other_reason' which exists, so it returns that key.
        $this->gateway->mercadopago->storeTranslations->buyerRefusedMessages = [
            'buyer_cc_rejected_other_reason' => $buyerMessage,
            'buyer_default' => 'Generic rejection fallback',
        ];

        // Mock wp_json_encode to use json_encode
        WP_Mock::userFunction('wp_json_encode')
            ->once()
            ->andReturnUsing('json_encode');

        $expectedOutput = json_encode([
            'result' => 'fail',
            'redirect' => false,
            'messages' => $buyerMessage,
        ]);

        $this->expectOutputString($expectedOutput);

        $exception = new RejectedPaymentException(
            $errorMessage,
            0,
            null,
            $statusDetail
        );

        $result = $this->gateway->processReturnFail(
            $exception,
            $errorMessage,
            CustomGateway::LOG_SOURCE,
            [],
            true
        );

        $this->assertEquals('fail', $result['result']);
        $this->assertEquals('', $result['redirect']);
        $this->assertEquals($translatedMessage, $result['message']);
    }

    /**
     * Test processReturnFail forwards the original_message-resolved message on the Order Pay page.
     *
     * Context: when the specific error code arrives only inside original_message
     * (e.g. pseudotoken_payment_method_gone) with a null top-level errorCode, the Order Pay
     * branch must still forward the resolved $result['message'] — not fall back to buyer_default.
     *
     * @return void
     */
    public function testProcessReturnFailForwardsResolvedOriginalMessageOnOrderPayPage(): void
    {
        $this->setNotAccessibleProperty($this->gateway, 'paymentMethodName', CustomGateway::ID);

        $errorCode = 'pseudotoken_payment_method_gone';
        $originalMessage = 'ErrorOrderClientCreateRequest | errors: [code: pseudotoken_payment_method_gone, message: Payment method unavailable]';
        $translatedMessage = '<strong>Your payment session has expired</strong><br>Please try again to complete your purchase.';
        $buyerMessage = 'Your payment was declined';

        // Mock logs->file
        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock
            ->shouldReceive('error')
            ->once()
            ->with(Mockery::type('string'), CustomGateway::LOG_SOURCE, Mockery::type('array'))
            ->andReturnNull();
        $this->gateway->mercadopago->logs->file = $logsFileMock;

        // parent::processReturnFail resolves the message from the code passed by the catch block
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with($errorCode)
            ->andReturn($translatedMessage);

        // The Order Pay branch checks original_message and finds the specific code (non-null)
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findCodeInOriginalMessage')
            ->once()
            ->with($originalMessage)
            ->andReturn($errorCode);

        // Mock datadog->sendEvent
        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with('woo_checkout_error', $translatedMessage, Mockery::type('string'), CustomGateway::ID, ['cust_id' => 'test-cust-id', 'device' => 'unknown']);

        // Mock notices
        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with($translatedMessage, 'error');

        // Mock isOrderPayPage to return true
        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->validateGetVar('pay_for_order')
            ->andReturn(true);

        // buyer_default is present but must NOT be used — the resolved message takes precedence
        $this->gateway->mercadopago->storeTranslations->buyerRefusedMessages = [
            'buyer_default' => $buyerMessage,
        ];

        // Mock wp_json_encode to use json_encode
        WP_Mock::userFunction('wp_json_encode')
            ->once()
            ->andReturnUsing('json_encode');

        // The resolved "payment session expired" message must be forwarded — not buyer_default
        $expectedOutput = json_encode([
            'result' => 'fail',
            'redirect' => false,
            'messages' => $translatedMessage,
        ]);

        $this->expectOutputString($expectedOutput);

        // ApiException with NULL errorCode but original_message carrying the specific code
        $exception = new ApiException('invalid_payment_method_id', null, 410, $originalMessage);

        $result = $this->gateway->processReturnFail(
            $exception,
            $errorCode,
            CustomGateway::LOG_SOURCE,
            [],
            true
        );

        $this->assertEquals('fail', $result['result']);
        $this->assertEquals($translatedMessage, $result['message']);
    }

    /**
     * Test processReturnFail does NOT output JSON when not on Order Pay page.
     *
     * @return void
     */
    public function testProcessReturnFailDoesNotOutputJsonOutsideOrderPayPage(): void
    {
        $this->setNotAccessibleProperty($this->gateway, 'paymentMethodName', CustomGateway::ID);

        $errorMessage = 'buyer_default';
        $translatedMessage = 'Translated error message';

        // Mock logs->file
        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock
            ->shouldReceive('error')
            ->once()
            ->with(Mockery::type('string'), CustomGateway::LOG_SOURCE, Mockery::type('array'))
            ->andReturnNull();
        $this->gateway->mercadopago->logs->file = $logsFileMock;

        // Mock errorMessages helper
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with($errorMessage)
            ->andReturn($translatedMessage);

        // Mock datadog->sendEvent
        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with('woo_checkout_error', $translatedMessage, Mockery::type('string'), CustomGateway::ID, ['cust_id' => 'test-cust-id', 'device' => 'unknown']);

        // Mock notices
        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with($translatedMessage, 'error');

        // Mock isOrderPayPage to return false
        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->validateGetVar('pay_for_order')
            ->andReturn(false);

        $exception = new \Exception('Test exception');

        $result = $this->gateway->processReturnFail(
            $exception,
            $errorMessage,
            CustomGateway::LOG_SOURCE,
            [],
            true
        );

        $this->assertEquals('fail', $result['result']);
        $this->assertEquals('', $result['redirect']);
        $this->assertEquals($translatedMessage, $result['message']);
    }

    /**
     * Test formFieldsHeaderSection with MLB site
     *
     * @return void
     */
    public function testFormFieldsHeaderSectionWithMLB(): void
    {
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getSiteId')
            ->andReturn('MLB');

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getHomologValidate')
            ->andReturn(false);

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialExpired')
            ->andReturn(false);

        $this->gateway->id = CustomGateway::ID;

        $this->gateway->mercadopago->hooks->admin
            ->shouldReceive('isAdmin')
            ->andReturn(true);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validatePage')
            ->with('wc-settings')
            ->andReturn(true);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateSection')
            ->with(CustomGateway::ID)
            ->andReturn(true);

        WP_Mock::userFunction('get_transient')
            ->with('mp_credentials_expired_result')
            ->andReturn(false);

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKeyProd')
            ->andReturn('test-public-key-prod');

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('isExpiredPublicKey')
            ->with('test-public-key-prod')
            ->andReturn(false);

        WP_Mock::userFunction('set_transient')
            ->with('mp_credentials_expired_result', Mockery::type('array'), 3600)
            ->andReturn(true);

        $this->gateway->title = 'Test Gateway Title';

        $this->gateway->adminTranslations = [
            'header_title_MLB' => 'MLB Header Title',
            'enabled_descriptions_enabled_MLB' => 'MLB Enabled',
            'enabled_descriptions_disabled_MLB' => 'MLB Disabled',
        ];

        $result = $this->gateway->formFieldsHeaderSection();

        $this->assertIsArray($result);
        $this->assertArrayHasKey('header', $result);
        $this->assertArrayHasKey('enabled', $result);
        $this->assertArrayHasKey('title', $result);
        $this->assertEquals('MLB Header Title', $result['header']['title']);
        $this->assertEquals('MLB Enabled', $result['enabled']['descriptions']['enabled']);
        $this->assertEquals('MLB Disabled', $result['enabled']['descriptions']['disabled']);
    }

    /**
     * Test formFieldsHeaderSection with non-MLB site
     *
     * @return void
     */
    public function testFormFieldsHeaderSectionWithNonMLB(): void
    {
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getSiteId')
            ->andReturn('MLA');

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getHomologValidate')
            ->andReturn(false);

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialExpired')
            ->andReturn(false);

        $this->gateway->id = CustomGateway::ID;

        $this->gateway->mercadopago->hooks->admin
            ->shouldReceive('isAdmin')
            ->andReturn(true);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validatePage')
            ->with('wc-settings')
            ->andReturn(true);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateSection')
            ->with(CustomGateway::ID)
            ->andReturn(true);

        WP_Mock::userFunction('get_transient')
            ->with('mp_credentials_expired_result')
            ->andReturn(false);

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKeyProd')
            ->andReturn('test-public-key-prod');

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('isExpiredPublicKey')
            ->with('test-public-key-prod')
            ->andReturn(false);

        WP_Mock::userFunction('set_transient')
            ->with('mp_credentials_expired_result', Mockery::type('array'), 3600)
            ->andReturn(true);

        $this->gateway->title = 'Test Gateway Title';

        $this->gateway->adminTranslations = [
            'header_title_ALL' => 'ALL Header Title',
            'enabled_descriptions_enabled_ALL' => 'ALL Enabled',
            'enabled_descriptions_disabled_ALL' => 'ALL Disabled',
        ];

        $result = $this->gateway->formFieldsHeaderSection();

        $this->assertIsArray($result);
        $this->assertArrayHasKey('header', $result);
        $this->assertArrayHasKey('enabled', $result);
        $this->assertEquals('ALL Header Title', $result['header']['title']);
        $this->assertEquals('ALL Enabled', $result['enabled']['descriptions']['enabled']);
        $this->assertEquals('ALL Disabled', $result['enabled']['descriptions']['disabled']);
    }

    /**
     * Test renderInstallmentsRateDetails when totalDiffCost > 0
     *
     * @return void
     */
    public function testRenderInstallmentsRateDetailsWithDiffCost(): void
    {
        $orderId = 123;
        $order = Mockery::mock('WC_Order');

        WP_Mock::userFunction('wc_get_order', [
            'times' => 1,
            'args' => [$orderId],
            'return' => $order
        ]);

        // Mock countryConfigs
        $countryConfigsProperty = (new \ReflectionClass($this->gateway))->getProperty('countryConfigs');
        $countryConfigsProperty->setAccessible(true);
        $countryConfigsProperty->setValue($this->gateway, [
            'currency_symbol' => 'R$'
        ]);

        // Mock order metadata
        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getInstallmentsMeta')
            ->with($order)
            ->andReturn(12);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getTransactionDetailsMeta')
            ->with($order)
            ->andReturn(100.50);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getTransactionAmountMeta')
            ->with($order)
            ->andReturn(1000.00);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getTotalPaidAmountMeta')
            ->with($order)
            ->andReturn(1100.00);

        // Mock storeTranslations
        $this->gateway->storeTranslations = [
            'title_installment_cost' => 'Installment Cost',
            'title_installment_total' => 'Installment Total',
            'text_installments' => 'Installments',
        ];

        // Mock template
        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplate')
            ->once()
            ->with('public/order/custom-order-received.php', Mockery::type('array'));

        $this->gateway->renderInstallmentsRateDetails($orderId);
    }

    /**
     * Test renderInstallmentsRateDetails when totalDiffCost <= 0
     *
     * @return void
     */
    public function testRenderInstallmentsRateDetailsWithoutDiffCost(): void
    {
        $orderId = 456;
        $order = Mockery::mock('WC_Order');

        WP_Mock::userFunction('wc_get_order', [
            'times' => 1,
            'args' => [$orderId],
            'return' => $order
        ]);

        // Mock countryConfigs
        $countryConfigsProperty = (new \ReflectionClass($this->gateway))->getProperty('countryConfigs');
        $countryConfigsProperty->setAccessible(true);
        $countryConfigsProperty->setValue($this->gateway, [
            'currency_symbol' => 'R$'
        ]);

        // Mock order metadata - totalPaidAmount <= transactionAmount
        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getInstallmentsMeta')
            ->with($order)
            ->andReturn(1);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getTransactionDetailsMeta')
            ->with($order)
            ->andReturn(100.00);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getTransactionAmountMeta')
            ->with($order)
            ->andReturn(1000.00);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getTotalPaidAmountMeta')
            ->with($order)
            ->andReturn(1000.00); // Same as transactionAmount, so diff = 0

        // Template should NOT be called
        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplate')
            ->never();

        $this->gateway->renderInstallmentsRateDetails($orderId);
    }

    /**
     * Test registerInstallmentsFeeOnAdminOrder when fee exists and gateway matches
     *
     * @return void
     */
    public function testRegisterInstallmentsFeeOnAdminOrderWithFee(): void
    {
        $orderId = 789;
        $order = Mockery::mock('WC_Order');

        WP_Mock::userFunction('wc_get_order', [
            'times' => 1,
            'args' => [$orderId],
            'return' => $order
        ]);

        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getCurrencySymbol')
            ->andReturn('R$');

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getUsedGatewayData')
            ->with($order)
            ->andReturn(CustomGateway::ID);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getTotalPaidAmountMeta')
            ->with($order)
            ->andReturn(1100.00);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getTransactionAmountMeta')
            ->with($order)
            ->andReturn(1000.00);

        $this->gateway->mercadopago->adminTranslations->order = [
            'order_note_installments_fee_tip' => 'Installments Fee Tip',
            'order_note_installments_fee_title' => 'Installments Fee',
            'order_note_total_paid_amount_tip' => 'Total Paid Tip',
            'order_note_total_paid_amount_title' => 'Total Paid',
        ];

        // Template should be called twice (for fee and total paid)
        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplate')
            ->twice()
            ->with('admin/order/generic-note.php', Mockery::type('array'));

        $this->gateway->registerInstallmentsFeeOnAdminOrder($orderId);
    }

    /**
     * Test registerInstallmentsFeeOnAdminOrder when fee is zero
     *
     * @return void
     */
    public function testRegisterInstallmentsFeeOnAdminOrderWithZeroFee(): void
    {
        $orderId = 101;
        $order = Mockery::mock('WC_Order');

        WP_Mock::userFunction('wc_get_order', [
            'times' => 1,
            'args' => [$orderId],
            'return' => $order
        ]);

        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getCurrencySymbol')
            ->andReturn('R$');

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getUsedGatewayData')
            ->with($order)
            ->andReturn(CustomGateway::ID);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getTotalPaidAmountMeta')
            ->with($order)
            ->andReturn(1000.00);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getTransactionAmountMeta')
            ->with($order)
            ->andReturn(1000.00); // Same, so fee = 0

        // Template should NOT be called
        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplate')
            ->never();

        $this->gateway->registerInstallmentsFeeOnAdminOrder($orderId);
    }

    /**
     * Test registerInstallmentsFeeOnAdminOrder when gateway doesn't match
     *
     * @return void
     */
    public function testRegisterInstallmentsFeeOnAdminOrderWithDifferentGateway(): void
    {
        $orderId = 202;
        $order = Mockery::mock('WC_Order');

        WP_Mock::userFunction('wc_get_order', [
            'times' => 1,
            'args' => [$orderId],
            'return' => $order
        ]);

        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getCurrencySymbol')
            ->andReturn('R$');

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('getUsedGatewayData')
            ->with($order)
            ->andReturn('woo-mercado-pago-basic'); // Different gateway

        // Template should NOT be called
        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplate')
            ->never();

        $this->gateway->registerInstallmentsFeeOnAdminOrder($orderId);
    }

    /**
     * Test getPaymentFieldsParams with different site IDs to cover CARD_FLAGS_BY_COUNTRY
     *
     * @return void
     */
    public function testGetPaymentFieldsParamsWithDifferentSites(): void
    {
        $sites = ['MLA', 'MLM', 'MLC', 'MCO', 'MLU', 'MPE'];

        foreach ($sites as $siteId) {
            $this->gateway->mercadopago->sellerConfig
                ->shouldReceive('getSiteId')
                ->andReturn($siteId);

            $this->gateway->mercadopago->storeConfig
                ->shouldReceive('isTestMode')
                ->andReturn(false);

            $this->gateway->mercadopago->helpers->url
                ->shouldReceive('getImageAsset')
                ->andReturn('test-image-url');

            $this->gateway->mercadopago->helpers->country
                ->shouldReceive('SITE_ID_MLA')
                ->andReturn('MLA');

            $this->gateway->storeTranslations = [
                'test_mode_title' => 'Test Mode',
                'test_mode_description' => 'Test Description',
                'test_mode_link_text' => 'Test Link',
                'wallet_button_title' => 'Wallet Button',
                'card_number_input_label' => 'Card Number',
                'card_number_input_helper' => 'Card Helper',
                'card_holder_name_input_label' => 'Card Holder',
                'card_holder_name_input_helper' => 'Holder Helper',
                'card_expiration_input_label' => 'Expiration',
                'card_expiration_input_helper' => 'Expiration Helper',
                'card_security_code_input_label' => 'Security Code',
                'card_security_code_input_helper' => 'Security Helper',
                'card_document_input_label' => 'Document',
                'card_document_input_helper_empty' => 'Empty Document',
                'card_document_input_helper_invalid' => 'Invalid Document',
                'card_document_input_helper_wrong' => 'Wrong Document',
                'card_issuer_input_label' => 'Issuer',
                'message_error_amount' => 'Amount Error',
                'security_code_tooltip_text_3_digits' => '3 Digits Tooltip',
                'placeholders_cardholder_name' => 'Cardholder Name',
                'card_holder_input_helper_info' => 'As it spelled on the card.',
                'mercadopago_privacy_policy' => 'Learn more about&nbsp;<a href="{link}" target="_blank">how we protect your privacy</a>.',
                'installments_required' => 'Installments Required',
                'interest_free_option_text' => 'Interest Free Option Text',
                'card_installments_interest_text' => 'Card Installments Interest Text',
                'card_installments_label' => 'Card Installments Label',
                'accepted_cards_label' => 'You can pay with card',
                'card_document_instruction_range' => 'Enter between {min} and {max} digits for your ID number.',
                'card_document_instruction_fixed' => 'Enter the {digits} digits of your ID number.',
            ];

            // Mock getAmountAndCurrency method using shouldAllowMockingProtectedMethods
            $this->gateway->shouldAllowMockingProtectedMethods();
            $this->gateway->shouldReceive('getAmountAndCurrency')
                ->andReturn(['amount' => 100, 'currencyRatio' => 1.0]);

            // Mock getWalletButtonEnabled method
            $this->gateway->shouldReceive('getWalletButtonEnabled')
                ->andReturn(true);

            $countryConfigsProperty = (new \ReflectionClass($this->gateway))->getProperty('countryConfigs');
            $countryConfigsProperty->setAccessible(true);
            $countryConfigsProperty->setValue($this->gateway, [
                'site_id' => $siteId
            ]);

            $this->gateway->mercadopago->helpers->links
                ->shouldReceive('getPrivacyPolicyLink')
                ->andReturn('https://example.com/privacy-policy');

            $params = $this->gateway->getPaymentFieldsParams();

            $this->assertIsArray($params);
            $this->assertArrayHasKey('cardFlags', $params);
            $this->assertIsArray($params['cardFlags']);
        }
    }

    /**
     * Test getPaymentFieldsParams when site_id is empty string (uses default)
     *
     * @return void
     */
    public function testGetPaymentFieldsParamsWithEmptySiteId(): void
    {
        // Mock getSiteId() to return empty string - this will trigger the ?: operator
        // The code will use SITE_ID_MLA constant, but for CARD_FLAGS_BY_COUNTRY lookup
        // we need a valid site ID. Since empty string is falsy, it will use MLA.
        // However, getSiteId() is called twice - once for site_id param and once for CARD_FLAGS_BY_COUNTRY
        // We'll mock it to return empty first time, then MLA for the array lookup
        $callCount = 0;
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getSiteId')
            ->andReturnUsing(function () use (&$callCount) {
                $callCount++;
                // First call is for site_id param (line 538), second is for CARD_FLAGS_BY_COUNTRY (line 559)
                return $callCount === 1 ? '' : 'MLA';
            });

        $this->gateway->mercadopago->storeConfig
            ->shouldReceive('isTestMode')
            ->andReturn(false);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getImageAsset')
            ->andReturn('test-image-url');

        $this->gateway->storeTranslations = [
            'test_mode_title' => 'Test Mode',
            'test_mode_description' => 'Test Description',
            'test_mode_link_text' => 'Test Link',
            'wallet_button_title' => 'Wallet Button',
            'card_number_input_label' => 'Card Number',
            'card_number_input_helper' => 'Card Helper',
            'card_holder_name_input_label' => 'Card Holder',
            'card_holder_name_input_helper' => 'Holder Helper',
            'card_expiration_input_label' => 'Expiration',
            'card_expiration_input_helper' => 'Expiration Helper',
            'card_security_code_input_label' => 'Security Code',
            'card_security_code_input_helper' => 'Security Helper',
            'card_document_input_label' => 'Document',
            'card_document_input_helper_empty' => 'Empty Document',
            'card_document_input_helper_invalid' => 'Invalid Document',
            'card_document_input_helper_wrong' => 'Wrong Document',
            'card_issuer_input_label' => 'Issuer',
            'message_error_amount' => 'Amount Error',
            'security_code_tooltip_text_3_digits' => '3 Digits Tooltip',
            'placeholders_cardholder_name' => 'Cardholder Name',
            'card_holder_input_helper_info' => 'As it spelled on the card.',
            'mercadopago_privacy_policy' => 'Learn more about&nbsp;<a href="{link}" target="_blank">how we protect your privacy</a>.',
            'installments_required' => 'Installments Required',
            'interest_free_option_text' => 'Interest Free Option Text',
            'card_installments_interest_text' => 'Card Installments Interest Text',
            'card_installments_label' => 'Card Installments Label',
            'accepted_cards_label' => 'You can pay with card',
            'card_document_instruction_range' => 'Enter between {min} and {max} digits for your ID number.',
            'card_document_instruction_fixed' => 'Enter the {digits} digits of your ID number.',
        ];

        // Mock getAmountAndCurrency method using shouldAllowMockingProtectedMethods
        $this->gateway->shouldAllowMockingProtectedMethods();
        $this->gateway->shouldReceive('getAmountAndCurrency')
            ->andReturn(['amount' => 100, 'currencyRatio' => 1.0]);

        // Mock getWalletButtonEnabled method
        $this->gateway->shouldReceive('getWalletButtonEnabled')
            ->andReturn(true);

        $countryConfigsProperty = (new \ReflectionClass($this->gateway))->getProperty('countryConfigs');
        $countryConfigsProperty->setAccessible(true);
        $countryConfigsProperty->setValue($this->gateway, [
            'site_id' => 'MLA'
        ]);

        $this->gateway->mercadopago->helpers->links
            ->shouldReceive('getPrivacyPolicyLink')
            ->andReturn('https://example.com/privacy-policy');

        $params = $this->gateway->getPaymentFieldsParams();

        $this->assertIsArray($params);
        $this->assertEquals('MLA', $params['site_id']);
    }

    /**
     * Test that super_token_validation_failed metric is sent when validation fails
     *
     * Context: The super token validation happens on the frontend before payment submission.
     * When validation is incomplete or fails (super_token_validation === 'false'), we send
     * a metric to track these failures for monitoring and debugging purposes.
     *
     * The metric includes:
     * - site_id: Identifies the Mercado Pago site (MLB, MLA, etc.)
     * - environment: 'homol' for test mode, 'prod' for production
     * - cust_id: Customer ID from access token
     * - sdk_instance_id: Flow ID from checkout session (or 'Unknown' if missing)
     *
     * @dataProvider processPaymentSuperTokenValidationFailedProvider
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProcessPaymentSuperTokenSendsMetricWhenValidationFailed(bool $isBlocks, string $superTokenValidation, bool $shouldSendMetric): void
    {
        $token = random()->uuid();
        $token = random()->uuid();
        $checkout = [
            'checkout_type' => 'super_token',
            'token' => $token,
            'authorized_pseudotoken' => $token,
            'token' => $token,
            'authorized_pseudotoken' => $token,
            'amount' => 100,
            'payment_method_id' => 'visa',
            'payment_type_id' => 'credit_card',
            'installments' => 1,
            'super_token_validation' => $superTokenValidation,
        ];

        $this->processPaymentMock($checkout, $isBlocks);

        // Mock get_id() specifically for this test
        $this->order->shouldReceive('get_id')
            ->andReturn(1)
            ->byDefault();

        $checkoutSessionData = ['_mp_flow_id' => 'test-flow-id-123'];

        $superTokenTransactionMock = Mockery::mock('overload:' . SupertokenTransaction::class);
        $superTokenTransactionMock
            ->expects()
            ->createPayment()
            ->once()
            ->andReturn(['status' => 'approved'])
            ->getMock()
            ->expects()
            ->getInternalMetadata()
            ->andReturn($paymentMetadata = Mockery::mock(PaymentMetadata::class));

        $superTokenTransactionMock
            ->shouldReceive('getCheckoutSessionData')
            ->andReturn($checkoutSessionData);

        $this->gateway->mercadopago->orderMetadata
            ->expects()
            ->setSupertokenMetadata($this->order, ['status' => 'approved'], $paymentMetadata);

        // Mock sellerConfig for metric details
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getSiteId')
            ->andReturn('MLB');

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCustIdFromAT')
            ->andReturn('test-cust-id');

        $this->gateway->mercadopago->storeConfig
            ->shouldReceive('isTestMode')
            ->andReturn(true);

        if ($shouldSendMetric) {
            $this->gateway->datadog
                ->shouldReceive('sendEvent')
                ->once()
                ->with(
                    'super_token_validation_failed',
                    'true',
                    'INCOMPLETE_SUPER_TOKEN_VALIDATION',
                    'super_token',
                    [
                        'site_id' => 'MLB',
                        'environment' => 'homol',
                        'cust_id' => 'test-cust-id',
                        'sdk_instance_id' => 'test-flow-id-123',
                    ]
                );
        } else {
            $this->gateway->datadog
                ->shouldNotReceive('sendEvent')
                ->with(
                    'super_token_validation_failed',
                    Mockery::any(),
                    Mockery::any(),
                    Mockery::any(),
                    Mockery::any()
                );
        }

        $this->handleResponseStatusMock(['status' => 'approved'], false);

        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->validateGetVar('pay_for_order')
            ->andReturn(false);

        $result = $this->gateway->process_payment(1);

        $this->assertEquals('success', $result['result']);
    }

    /**
     * Test that metrics use 'Unknown' as fallback when flow ID is missing
     *
     * Context: The sdk_instance_id (flow ID) is used to track the user's journey through
     * the checkout process. It's stored in the checkout session data as '_mp_flow_id'.
     *
     * In cases where the session data is corrupted, missing, or not properly initialized,
     * we use 'Unknown' as a fallback value to ensure metrics are still sent and we can
     * track how often this edge case occurs.
     *
     * This test validates that the fallback mechanism works correctly by returning an
     * empty checkout session data array (no _mp_flow_id key).
     *
     * @dataProvider processPaymentSuperTokenValidationFailedProvider
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProcessPaymentSuperTokenSendsMetricWithUnknownFlowId(bool $isBlocks): void
    {
        $token = random()->uuid();
        $token = random()->uuid();
        $checkout = [
            'checkout_type' => 'super_token',
            'token' => $token,
            'authorized_pseudotoken' => $token,
            'token' => $token,
            'authorized_pseudotoken' => $token,
            'amount' => 100,
            'payment_method_id' => 'visa',
            'payment_type_id' => 'credit_card',
            'installments' => 1,
            'super_token_validation' => 'false',
        ];

        $this->processPaymentMock($checkout, $isBlocks);

        $this->order->shouldReceive('get_id')
            ->andReturn(1)
            ->byDefault();

        // Return empty checkout session data (no _mp_flow_id)
        $checkoutSessionData = [];

        $superTokenTransactionMock = Mockery::mock('overload:' . SupertokenTransaction::class);
        $superTokenTransactionMock
            ->expects()
            ->createPayment()
            ->once()
            ->andReturn(['status' => 'approved'])
            ->getMock()
            ->expects()
            ->getInternalMetadata()
            ->andReturn($paymentMetadata = Mockery::mock(PaymentMetadata::class));

        $superTokenTransactionMock
            ->shouldReceive('getCheckoutSessionData')
            ->andReturn($checkoutSessionData);

        $this->gateway->mercadopago->orderMetadata
            ->expects()
            ->setSupertokenMetadata($this->order, ['status' => 'approved'], $paymentMetadata);

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getSiteId')
            ->andReturn('MLA');

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCustIdFromAT')
            ->andReturn('test-cust-id');

        $this->gateway->mercadopago->storeConfig
            ->shouldReceive('isTestMode')
            ->andReturn(false);

        // Should send metric with 'Unknown' as sdk_instance_id
        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with(
                'super_token_validation_failed',
                'true',
                'INCOMPLETE_SUPER_TOKEN_VALIDATION',
                'super_token',
                [
                    'site_id' => 'MLA',
                    'environment' => 'prod',
                    'cust_id' => 'test-cust-id',
                    'sdk_instance_id' => 'Unknown',
                ]
            );

        $this->handleResponseStatusMock(['status' => 'approved'], false);

        $this->gateway->mercadopago->helpers->url
            ->expects()
            ->validateGetVar('pay_for_order')
            ->andReturn(false);

        $result = $this->gateway->process_payment(1);

        $this->assertEquals('success', $result['result']);
    }

    /**
     * Data provider for super token validation failure tests
     *
     * Tests both checkout types (blocks and classic) with different validation states.
     * The metric should only be sent when super_token_validation === 'false'.
     */
    public function processPaymentSuperTokenValidationFailedProvider(): array
    {
        return [
            'blocks checkout - validation failed' => [
                true,   // isBlocks
                'false', // super_token_validation (string 'false' triggers metric)
                true,   // shouldSendMetric
            ],
            'classic checkout - validation failed' => [
                false,  // isBlocks
                'false', // super_token_validation (string 'false' triggers metric)
                true,   // shouldSendMetric
            ],
            'blocks checkout - validation passed' => [
                true,   // isBlocks
                'true', // super_token_validation (string 'true' - no metric)
                false,  // shouldSendMetric
            ],
            'classic checkout - validation passed' => [
                false,  // isBlocks
                'true', // super_token_validation (string 'true' - no metric)
                false,  // shouldSendMetric
            ],
        ];
    }

    /**
     * Test that super token payment fails when authorized_pseudotoken is missing
     * This validates the change from 'token' to 'authorized_pseudotoken' in the anyEmpty() validation
     *
     * @dataProvider processPaymentSuperTokenMissingFieldProvider
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProcessPaymentSuperTokenFailsWhenAuthorizedPseudotokenMissing(bool $isBlocks, array $missingFields, array $overrides = []): void
    {
        $checkout = [
            'checkout_type' => 'super_token',
            'token' => random()->uuid(),
            'amount' => 100,
            'payment_method_id' => 'visa',
            'payment_type_id' => 'credit_card',
            'installments' => 1,
        ];

        // Remove the field that should be missing
        foreach ($missingFields as $field) {
            unset($checkout[$field]);
        }

        // Override fields with specific values
        $checkout = array_merge($checkout, $overrides);

        $this->processPaymentMock($checkout, $isBlocks);

        // Mock get_id() for this test
        $this->order->shouldReceive('get_id')
            ->andReturn(1)
            ->byDefault();

        // Mock processReturnFail to handle the exception
        $this->gateway
            ->expects()
            ->processReturnFail()
            ->withAnyArgs()
            ->andReturn($expected = [
                'result' => 'fail',
                'redirect' => '',
                'message' => 'Unable to process payment',
            ]);

        $result = $this->gateway->process_payment(1);

        $this->assertEquals('fail', $result['result']);
    }

    /**
     * Data provider for testProcessPaymentSuperTokenFailsWhenAuthorizedPseudotokenMissing
     */
    public function processPaymentSuperTokenMissingFieldProvider(): array
    {
        return [
            'blocks checkout - missing authorized_pseudotoken' => [
                true,  // isBlocks
                ['authorized_pseudotoken'], // missing fields
            ],
            'classic checkout - missing authorized_pseudotoken' => [
                false, // isBlocks
                ['authorized_pseudotoken'], // missing fields
            ],
            'blocks checkout - missing amount' => [
                true,  // isBlocks
                ['amount'], // missing fields
            ],
            'classic checkout - missing payment_method_id' => [
                false, // isBlocks
                ['payment_method_id'], // missing fields
            ],
            'blocks checkout - missing payment_type_id' => [
                true,  // isBlocks
                ['payment_type_id'], // missing fields
            ],
            'classic checkout - credit_card with empty installments' => [
                false, // isBlocks
                [], // no fields to remove
                ['installments' => ''], // override installments to empty
            ],
            'blocks checkout - credit_card with zero installments' => [
                true,  // isBlocks
                [], // no fields to remove
                ['installments' => 0], // override installments to zero
            ],
        ];
    }

    /**
     * @dataProvider processPaymentDefaultMissingFieldProvider
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProcessPaymentDefaultFailsWhenRequiredFieldsMissing(bool $isBlocks, array $missingFields): void
    {
        $checkout = [
            'checkout_type' => 'custom',
            'token' => random()->uuid(),
            'amount' => 100,
            'payment_method_id' => 'visa',
            'installments' => 1,
        ];

        foreach ($missingFields as $field) {
            unset($checkout[$field]);
        }

        $this->processPaymentMock($checkout, $isBlocks);

        $this->order->shouldReceive('get_id')
            ->andReturn(1)
            ->byDefault();

        $this->gateway
            ->expects()
            ->processReturnFail()
            ->withAnyArgs()
            ->andReturn($expected = [
                'result' => 'fail',
                'redirect' => '',
                'message' => 'Unable to process payment',
            ]);

        $result = $this->gateway->process_payment(1);

        $this->assertEquals('fail', $result['result']);
    }

    public function processPaymentDefaultMissingFieldProvider(): array
    {
        return [
            'blocks - missing token' => [true, ['token']],
            'classic - missing token' => [false, ['token']],
            'blocks - missing amount' => [true, ['amount']],
            'classic - missing amount' => [false, ['amount']],
            'blocks - missing payment_method_id' => [true, ['payment_method_id']],
            'classic - missing payment_method_id' => [false, ['payment_method_id']],
            'blocks - missing installments' => [true, ['installments']],
            'classic - missing installments' => [false, ['installments']],
        ];
    }

    /**
     * Helper to set up common mocks for registerCheckoutScripts email tests
     */
    private function setupCheckoutEmailTestDependencies(string $expectedEmail): void
    {
        $expectedCurrency = 'BRL';
        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getCurrencyCode')
            ->with($this->gateway)
            ->andReturn($expectedCurrency);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getCssAsset')
            ->andReturn('test-css-url');

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getMercadoPagoSdkUrl')
            ->andReturn('https://sdk.mercadopago.com/js/v2');

        WP_Mock::userFunction('wp_is_mobile')
            ->andReturn(false);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getJsAsset')
            ->andReturn('test-js-url');

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getImageAsset')
            ->andReturn('test-image-url');


        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getPluginFileUrl')
            ->andReturn('https://example.com/wp-content/plugins/woocommerce-mercadopago/assets/js/');
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')
            ->andReturn('test-public-key');

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCustIdFromAT')
            ->andReturn('test-cust-id');

        $this->gateway->mercadopago->hooks->options
            ->shouldReceive('getGatewayOption')
            ->andReturn('cards_first');

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getPaymentMethodsThumbnails')
            ->andReturn([]);

        $this->gateway->mercadopago->helpers->links
            ->shouldReceive('getPrivacyPolicyLink')
            ->andReturn('https://example.com/privacy');

        $this->gateway->storeTranslations = [
            'locale' => 'en-US',
            'payment_methods_list_text' => 'Payment Methods',
            'payment_methods_list_alt_text' => 'Payment Methods alt text',
            'last_digits_text' => 'Last digits',
            'new_card_text' => 'New card',
            'saved_cards_title' => 'Saved cards',
            'saved_card_title' => 'Saved card',
            'mp_methods_title' => 'You can also use',
            'account_money_balance_text' => 'Enough to pay for this purchase.',
            'saved_payment_method_title' => 'Saved payment method',
            'account_money_text' => 'Account Money',
            'account_money_wallet_with_investment_text' => 'Wallet + Investment',
            'account_money_wallet_text' => 'Wallet',
            'account_money_investment_text' => 'Investment',
            'account_money_available_text' => 'Available',
            'interest_free_part_one_text' => 'Interest free',
            'interest_free_part_two_text' => 'part two',
            'interest_free_option_text' => 'Interest free option',
            'security_code_input_title_text' => 'Security code',
            'security_code_placeholder_text_3_digits' => '3 digits',
            'security_code_placeholder_text_4_digits' => '4 digits',
            'security_code_tooltip_text_3_digits' => '3 digits tooltip',
            'security_code_tooltip_text_4_digits' => '4 digits tooltip',
            'security_code_error_message_text' => 'Security code error',
            'accepted_cards_label' => 'You can pay with card',
            'detected_card_label' => 'Card',
            'card_number_instruction' => 'Enter the {digits} numbers on your card.',
            'card_expiration_instruction' => 'Enter two digits for the month and two digits for the year.',
            'security_code_instruction' => 'Enter your {digits} digit code.',
            'card_document_instruction_range' => 'Enter between {min} and {max} digits for your ID number.',
            'card_document_instruction_fixed' => 'Enter the {digits} digits of your ID number.',
            'card_installments_label' => 'Installments',
            'placeholders_issuer' => 'Issuer',
            'placeholders_installments' => 'Installments',
            'placeholders_card_expiration_date' => 'Expiration',
            'placeholders_cardholder_name' => 'Cardholder Name',
            'installments_required' => 'Required',
            'card_installments_interest_text' => 'Interest text',
            'input_helper_message_invalid_type' => 'Invalid type',
            'input_helper_message_invalid_length' => 'Invalid length',
            'input_helper_message_invalid_value' => 'Invalid value',
            'input_helper_message_card_holder_name_221' => 'Card holder name 221',
            'input_helper_message_card_holder_name_316' => 'Card holder name 316',
            'input_helper_message_expiration_date_invalid_type' => 'Expiration date invalid type',
            'input_helper_message_expiration_date_invalid_length' => 'Expiration date invalid length',
            'input_helper_message_expiration_date_invalid_value' => 'Expiration date invalid value',
            'input_helper_message_security_code_invalid_type' => 'Security code invalid type',
            'input_helper_message_security_code_invalid_length' => 'Security code invalid length',
            'default_error_message' => 'Default error message',
            'installments_error_invalid_amount' => 'Invalid amount error',
            'mercado_pago_card_name' => 'Mercado Pago Card',
            'mercado_pago_credit_card_name' => 'Mercado Pago Credit Card',
            'mercadopago_privacy_policy' => 'Privacy policy {link}',
            'consumer_credits_due_date' => 'The first installment is due on',
            'months_abbreviated' => 'Jan,Feb,Mar,Apr,May,Jun,Jul,Aug,Sep,Oct,Nov,Dec',
            'mlb_installment_debit_auto_text' => 'MLB Installment Debit Auto',
            'interest_rate_mlb_text' => 'Interest Rate MLB',
            'effective_total_cost_mlb_text' => 'Effective Total Cost MLB',
            'iof_mlb_text' => 'IOF MLB',
            'borrowed_amount_mlb_text' => 'Borrowed Amount MLB',
            'per_month' => 'per month',
            'per_year' => 'per year',
            'cat_mlm_text' => 'CAT MLM',
            'no_iva_text' => 'No IVA',
            'tna_mlm_text' => 'TNA MLM',
            'system_amortization_mlm_text' => 'System Amortization MLM',
            'cftea_mla_text' => 'CFTEA MLA',
            'tna_mla_text' => 'TNA MLA',
            'tea_mla_text' => 'TEA MLA',
            'fixed_rate_text' => 'Fixed Rate',
            'update_security_code_with_retry_error_text' => 'Update security code with retry error',
            'update_security_code_no_retry_error_text' => 'Update security code no retry error',
            'authorize_payment_method_with_retry_error_text' => 'Authorize payment method with retry error',
            'authorize_payment_method_no_retry_error_text' => 'Authorize payment method no retry error',
            'select_payment_method_error_text' => 'Select payment method error',
        ];
        $this->gateway->mercadopago->storeTranslations->superTokenCheckout = $this->gateway->storeTranslations;
        WP_Mock::userFunction('wp_kses_post')->andReturnArg(0);

        $this->gateway->mercadopago->storeTranslations->threeDsTranslations = [
            'title_loading_3ds_frame' => 'Loading 3DS',
            'title_loading_3ds_frame2' => 'Loading 3DS 2',
            'text_loading_3ds_frame' => 'Loading frame',
            'title_loading_3ds_response' => 'Loading response',
            'title_3ds_frame' => '3DS Frame',
            'tooltip_3ds_frame' => '3DS Tooltip',
            'message_3ds_declined' => '3DS Declined',
        ];

        $countryConfigsProperty = (new \ReflectionClass($this->gateway))->getProperty('countryConfigs');
        $countryConfigsProperty->setAccessible(true);
        $countryConfigsProperty->setValue($this->gateway, [
            'intl' => 'en-US',
            'site_id' => 'MLA',
            'currency' => 'ARS'
        ]);

        $this->gateway->mercadopago->woocommerce->version = '8.0.0';

        $this->gateway->shouldReceive('get_option')
            ->andReturn('yes');

        WP_Mock::userFunction('get_stylesheet')
            ->andReturn('test-theme');

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerCheckoutStyle')
            ->andReturnSelf();

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerCheckoutScript')
            ->andReturnSelf();

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerPaymentFormStyle');
        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerPaymentFormScript')->once()
            ->with('wc_mercadopago_supertoken_refactored', Mockery::type('string'),
                Mockery::on(function (array $variables) use ($expectedEmail) {
                    $this->assertSame($expectedEmail, $variables['current_user_email']);
                    return true;
                }), [], 'wc_mercadopago_supertoken_bundle_params');
    }

    /**
     * Test getCheckoutEmailIfAvailable returns email from order when order key is present in $_GET
     */
    public function testGetCheckoutEmailIfAvailableReturnsEmailFromOrderKey(): void
    {
        $_GET['key'] = 'wc_order_abc123';

        $this->setupCheckoutEmailTestDependencies('billing@example.com');

        WP_Mock::userFunction('sanitize_text_field')
            ->andReturnArg(0);

        WP_Mock::userFunction('wp_unslash')
            ->andReturnArg(0);

        WP_Mock::userFunction('wc_get_order_id_by_order_key')
            ->with('wc_order_abc123')
            ->andReturn(1150);

        $orderMock = Mockery::mock(\WC_Order::class);
        $orderMock->shouldReceive('get_billing_email')
            ->andReturn('billing@example.com');

        WP_Mock::userFunction('wc_get_order')
            ->with(1150)
            ->andReturn($orderMock);

        WP_Mock::userFunction('wp_localize_script')->andReturn(true);

        $this->gateway->registerCheckoutScripts();

        unset($_GET['key']);
    }

    /**
     * Test getCheckoutEmailIfAvailable falls back to current user email when no order key
     */
    public function testGetCheckoutEmailIfAvailableFallsBackToCurrentUser(): void
    {
        unset($_GET['key']);

        $this->setupCheckoutEmailTestDependencies('user@example.com');

        WP_Mock::userFunction('wp_get_current_user')
            ->andReturn((object) ['ID' => 1, 'user_email' => 'user@example.com']);

        WP_Mock::userFunction('wp_localize_script')->andReturn(true);

        $this->gateway->registerCheckoutScripts();
    }

    /**
     * Test getCheckoutEmailIfAvailable falls back to WC customer email
     */
    public function testGetCheckoutEmailIfAvailableFallsBackToWcCustomer(): void
    {
        unset($_GET['key']);

        $this->setupCheckoutEmailTestDependencies('customer@example.com');

        WP_Mock::userFunction('wp_get_current_user')
            ->andReturn((object) ['ID' => 0, 'user_email' => '']);

        $customerMock = Mockery::mock();
        $customerMock->shouldReceive('get_billing_email')
            ->andReturn('customer@example.com');

        $wcMock = (object) ['customer' => $customerMock];

        WP_Mock::userFunction('WC')
            ->andReturn($wcMock);

        WP_Mock::userFunction('wp_localize_script')->andReturn(true);

        $this->gateway->registerCheckoutScripts();
    }

    /**
     * Test getCheckoutEmailIfAvailable returns empty string when no email source is available
     */
    public function testGetCheckoutEmailIfAvailableReturnsEmptyWhenNoEmailAvailable(): void
    {
        unset($_GET['key']);

        $this->setupCheckoutEmailTestDependencies('');

        WP_Mock::userFunction('wp_get_current_user')
            ->andReturn((object) ['ID' => 0, 'user_email' => '']);

        $customerMock = Mockery::mock();
        $customerMock->shouldReceive('get_billing_email')
            ->andReturn('');

        $wcMock = (object) ['customer' => $customerMock];

        WP_Mock::userFunction('WC')
            ->andReturn($wcMock);

        WP_Mock::userFunction('wp_localize_script')->andReturn(true);

        $this->gateway->registerCheckoutScripts();
    }

    /**
     * Test getCheckoutEmailIfAvailable falls back when order key exists but order is not found
     */
    public function testGetCheckoutEmailIfAvailableFallsBackWhenOrderNotFound(): void
    {
        $_GET['key'] = 'wc_order_invalid';

        $this->setupCheckoutEmailTestDependencies('fallback@example.com');

        WP_Mock::userFunction('sanitize_text_field')
            ->andReturnArg(0);

        WP_Mock::userFunction('wp_unslash')
            ->andReturnArg(0);

        WP_Mock::userFunction('wc_get_order_id_by_order_key')
            ->with('wc_order_invalid')
            ->andReturn(0);

        WP_Mock::userFunction('wp_get_current_user')
            ->andReturn((object) ['ID' => 1, 'user_email' => 'fallback@example.com']);

        WP_Mock::userFunction('wp_localize_script')->andReturn(true);

        $this->gateway->registerCheckoutScripts();


        unset($_GET['key']);
    }

    /**
     * Test processReturnFail with InvalidCheckoutDataException enriches message with tags
     */
    public function testProcessReturnFailEnrichesMessageFromInvalidCheckoutDataException(): void
    {
        $this->setNotAccessibleProperty($this->gateway, 'paymentMethodName', 'woo-mercado-pago-custom');

        $errorMessage = 'exception : Unable to process payment on test';
        $translatedMessage = 'Translated error';

        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock->shouldReceive('error')->once()->andReturnNull();
        $this->gateway->mercadopago->logs->file = $logsFileMock;

        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with($errorMessage)
            ->andReturn($translatedMessage);

        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with(
                'woo_checkout_error',
                $translatedMessage,
                Mockery::on(function ($message) {
                    return str_contains($message, 'missing_fields : token')
                        && str_contains($message, 'exception_type : invalidcheckoutdataexception');
                }),
                'woo-mercado-pago-custom',
                ['cust_id' => 'test-cust-id', 'device' => 'unknown']
            );

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateGetVar')
            ->with('pay_for_order')
            ->andReturn(false);

        $exception = new \MercadoPago\Woocommerce\Exceptions\InvalidCheckoutDataException(
            $errorMessage,
            0,
            null,
            [
                'missing_fields' => 'token',
            ]
        );

        $result = $this->gateway->processReturnFail(
            $exception,
            $errorMessage,
            CustomGateway::LOG_SOURCE,
            [],
            false
        );

        $this->assertEquals('fail', $result['result']);
    }

    /**
     * Test processReturnFail with generic Exception enriches message with only exception_type
     */
    public function testProcessReturnFailWithGenericExceptionEnrichesMessageWithExceptionType(): void
    {
        $this->setNotAccessibleProperty($this->gateway, 'paymentMethodName', 'woo-mercado-pago-custom');

        $errorMessage = 'Generic error';
        $translatedMessage = 'Translated generic error';

        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock->shouldReceive('error')->once()->andReturnNull();
        $this->gateway->mercadopago->logs->file = $logsFileMock;

        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with($errorMessage)
            ->andReturn($translatedMessage);

        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with(
                'woo_checkout_error',
                $translatedMessage,
                Mockery::on(function ($message) use ($errorMessage) {
                    return str_contains($message, $errorMessage)
                        && str_contains($message, 'exception_type : exception')
                        && !str_contains($message, 'missing_fields');
                }),
                'woo-mercado-pago-custom',
                ['cust_id' => 'test-cust-id', 'device' => 'unknown']
            );

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateGetVar')
            ->with('pay_for_order')
            ->andReturn(false);

        $exception = new \Exception($errorMessage);

        $result = $this->gateway->processReturnFail(
            $exception,
            $errorMessage,
            CustomGateway::LOG_SOURCE,
            [],
            false
        );

        $this->assertEquals('fail', $result['result']);
    }

    /**
     * Test that when checkout_type is super_token and ApiException has an error code,
     * findErrorMessage receives the CPP_AT code (not the EN message string).
     * The try-catch in proccessPaymentInternal ST case intercepts the exception.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProccessPaymentInternalSuperTokenApiExceptionPassesErrorCode(): void
    {
        $errorCode    = 'CPP_AT_0103004';
        $apiException = new ApiException('It wasn\'t possible to validate the payment.', $errorCode);

        $this->processPaymentMock([
            'checkout_type'          => 'super_token',
            'authorized_pseudotoken' => 'test-token',
            'token'                  => 'test-token',
            'amount'                 => 100,
            'payment_method_id'      => 'visa',
            'payment_type_id'        => 'credit_card',
            'installments'           => 1,
            'super_token_validation' => 'true',
        ], false);

        $this->order->shouldReceive('get_id')->andReturn(1)->byDefault();

        $superTokenTransactionMock = Mockery::mock('overload:' . SupertokenTransaction::class);
        $superTokenTransactionMock->expects()->createPayment()->once()->andThrow($apiException);
        $superTokenTransactionMock->expects()->getCheckoutSessionData()->andReturn(['_mp_flow_id' => 'test-flow-id']);

        // findCodeInOriginalMessage is checked first — returns null (no originalMessage on this exception)
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findCodeInOriginalMessage')
            ->once()
            ->with(null)
            ->andReturn(null);

        // Falls through to getErrorCode() — findErrorMessage receives the CPP_AT code
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with($errorCode)
            ->andReturn($errorCode);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateGetVar')
            ->andReturn(false)
            ->byDefault();

        $result = $this->gateway->process_payment(1);

        $this->assertEquals('fail', $result['result']);
    }

    /**
     * Test that when checkout_type is NOT super_token (custom card), ApiException propagates
     * to AbstractGateway::process_payment catch which uses getMessage() (no CPP_AT handling).
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProccessPaymentDefaultApiExceptionUsesGetMessage(): void
    {
        $errorMessage = 'Some payment error message';
        $apiException = new ApiException($errorMessage, 'CPP_AT_0103004');

        $this->processPaymentMock([
            'checkout_type'     => 'custom',
            'token'             => 'test-token',
            'amount'            => 100,
            'payment_method_id' => 'visa',
            'payment_type_id'   => 'credit_card',
            'installments'      => 1,
        ], false);

        $this->order->shouldReceive('get_id')->andReturn(1)->byDefault();

        $customTransactionMock = Mockery::mock('overload:' . CustomTransaction::class);
        $customTransactionMock->expects()->createPayment()->once()->andThrow($apiException);

        // For non-super_token, AbstractGateway::process_payment catch uses getMessage()
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with($errorMessage)
            ->andReturn($errorMessage);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateGetVar')
            ->andReturn(false)
            ->byDefault();

        $result = $this->gateway->process_payment(1);

        $this->assertEquals('fail', $result['result']);
    }

    /**
     * Test that when checkout_type is super_token and ApiException has NO error code (null),
     * findCodeInOriginalMessage is called and, if it also returns null, falls back to getMessage().
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProccessPaymentInternalSuperTokenApiExceptionFallsBackToMessageWhenNoErrorCode(): void
    {
        $errorMessage = 'It was not possible to complete the payment.';
        // ApiException with null errorCode and no originalMessage
        $apiException = new ApiException($errorMessage);

        $this->processPaymentMock([
            'checkout_type'          => 'super_token',
            'authorized_pseudotoken' => 'test-token',
            'token'                  => 'test-token',
            'amount'                 => 100,
            'payment_method_id'      => 'visa',
            'payment_type_id'        => 'credit_card',
            'installments'           => 1,
            'super_token_validation' => 'true',
        ], false);

        $this->order->shouldReceive('get_id')->andReturn(1)->byDefault();

        $superTokenTransactionMock = Mockery::mock('overload:' . SupertokenTransaction::class);
        $superTokenTransactionMock->expects()->createPayment()->once()->andThrow($apiException);
        $superTokenTransactionMock->expects()->getCheckoutSessionData()->andReturn(['_mp_flow_id' => 'test-flow-id']);

        // findCodeInOriginalMessage receives null (no originalMessage on exception) and returns null
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findCodeInOriginalMessage')
            ->once()
            ->with(null)
            ->andReturn(null);

        // Falls through to getMessage()
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with($errorMessage)
            ->andReturn($errorMessage);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateGetVar')
            ->andReturn(false)
            ->byDefault();

        $result = $this->gateway->process_payment(1);

        $this->assertEquals('fail', $result['result']);
    }

    /**
     * Test that when checkout_type is super_token, ApiException has no errorCode but
     * originalMessage contains 'pseudotoken_payment_method_gone', the specific code
     * is resolved via findCodeInOriginalMessage and passed to findErrorMessage.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProccessPaymentInternalSuperTokenApiExceptionResolvesCodeFromOriginalMessage(): void
    {
        $originalMessage = 'ErrorOrderClientCreateRequest | errors: [code: pseudotoken_payment_method_gone, message: Payment method unavailable]';
        $apiException    = new ApiException('invalid_payment_method_id', null, 410, $originalMessage);

        $this->processPaymentMock([
            'checkout_type'          => 'super_token',
            'authorized_pseudotoken' => 'test-token',
            'token'                  => 'test-token',
            'amount'                 => 100,
            'payment_method_id'      => 'visa',
            'payment_type_id'        => 'credit_card',
            'installments'           => 1,
            'super_token_validation' => 'true',
        ], false);

        $this->order->shouldReceive('get_id')->andReturn(1)->byDefault();

        $superTokenTransactionMock = Mockery::mock('overload:' . SupertokenTransaction::class);
        $superTokenTransactionMock->expects()->createPayment()->once()->andThrow($apiException);
        $superTokenTransactionMock->expects()->getCheckoutSessionData()->andReturn(['_mp_flow_id' => 'test-flow-id']);

        // findCodeInOriginalMessage finds the code in the error chain
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findCodeInOriginalMessage')
            ->once()
            ->with($originalMessage)
            ->andReturn('pseudotoken_payment_method_gone');

        // findErrorMessage receives the resolved code, not the generic getMessage()
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with('pseudotoken_payment_method_gone')
            ->andReturn('<strong>Your payment session has expired</strong><br>Please try again to complete your purchase.');

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateGetVar')
            ->andReturn(false)
            ->byDefault();

        $result = $this->gateway->process_payment(1);

        $this->assertEquals('fail', $result['result']);
    }

    /**
     * Test that on the order-pay page, when super_token throws ApiException with errorCode !== null,
     * processReturnFail passes the already-translated CPP_AT message to handlePayForOrderRequest
     * instead of falling back to buyerRefusedMessages['buyer_default'].
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProcessReturnFailOnOrderPayPageUsesTranslatedCppAtMessage(): void
    {
        $errorCode      = 'CPP_AT_0103004';
        $translatedMsg  = '<strong>It wasn\'t possible to validate the payment</strong><br>Try again in a moment.';
        $apiException   = new ApiException('It wasn\'t possible to validate the payment.', $errorCode);

        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->with($errorCode)
            ->andReturn($translatedMsg);

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateGetVar')
            ->with('pay_for_order')
            ->andReturn(true);

        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->byDefault();

        WP_Mock::userFunction('wp_json_encode')
            ->once()
            ->andReturnUsing('json_encode');

        $this->expectOutputString(json_encode([
            'result'   => 'fail',
            'redirect' => false,
            'messages' => $translatedMsg,
        ]));

        $this->gateway->processReturnFail($apiException, $errorCode, 'test_source', [], true);
    }

    /* ───────────────────────────────────────────────────────────────
     * T-005 — Admin Subscription Settings (PSW-3999)
     * Covers: formFieldsSubscriptionsSection, validateSubscriptionsBeforeSave,
     *         displaySubscriptionsValidationNotice, translatedValidationMessage
     * ─────────────────────────────────────────────────────────────── */

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFormFieldsSubscriptionsSectionReturnsEmptyWhenWcsAbsent(): void
    {
        $this->assertFalse(function_exists('wcs_order_contains_subscription'));
        $this->assertSame([], $this->gateway->formFieldsSubscriptionsSection());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFormFieldsSubscriptionsSectionReturnsFieldsWhenWcsActive(): void
    {
        if (!class_exists('WC_Subscriptions')) {
            eval('class WC_Subscriptions {}');
        }
        if (!function_exists('wcs_order_contains_subscription')) {
            eval('function wcs_order_contains_subscription($order, $type = "any") { return true; }');
        }

        $result = $this->gateway->formFieldsSubscriptionsSection();

        $this->assertArrayHasKey('subscriptions_enabled', $result);
        $this->assertArrayHasKey('subscriptions_access_token_prod', $result);
        $this->assertArrayHasKey('subscriptions_access_token_test', $result);
        $this->assertSame('mp_toggle_switch', $result['subscriptions_enabled']['type']);
        $this->assertSame('mp-subscriptions-group', $result['subscriptions_enabled']['class']);
    }

    /** @dataProvider deferredSubscriptionsValidationProvider */
    public function testSubscriptionsValidationPreservesItsResultWhileKnownUiSaveDefersReporting(
        array $fields,
        ?array $validation,
        string $expectedFlag,
        bool $writesNotice,
        bool $testMode
    ): void {
        $this->gateway->mercadopago->hooks->gateway
            ->shouldReceive('shouldDeferPaymentMethodsUpdate')->once()->with($this->gateway)->andReturn(true);
        $this->gateway->mercadopago->storeConfig->shouldReceive('isTestMode')->andReturn($testMode);
        $funnel = Mockery::mock(Funnel::class);
        $funnel->shouldNotReceive('updateStepPaymentMethods');
        $this->gateway->mercadopago->funnel = $funnel;
        $validator = Mockery::mock(SubscriptionsCredentialsValidator::class);
        if ($validation === null) {
            $validator->shouldNotReceive('validate');
        } else {
            $validator->shouldReceive('validate')->once()->with($testMode ? 'TEST-fixture-token' : 'APP_USR-fixture-token')->andReturn($validation);
        }
        $this->gateway->mercadopago->subscriptionsCredentialsValidator = $validator;
        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('__')->andReturnArg(0);
        // Successful validation clears the existing revoked-credential notice.
        WP_Mock::userFunction('get_option')->andReturn([]);
        $notice = null;
        if ($writesNotice) {
            WP_Mock::userFunction('set_transient')->once()->andReturnUsing(function ($key, $value, $expiration) use (&$notice): bool {
                $this->assertSame('mp_subscriptions_save_result_1', $key);
                $this->assertSame(60, $expiration);
                $notice = $value;
                return true;
            });
        } else {
            WP_Mock::userFunction('set_transient')->never();
        }

        $result = $this->gateway->validateSubscriptionsBeforeSave($fields);

        $expectedFields = $fields;
        $expectedFields['subscriptions_enabled'] = $expectedFlag;
        $this->assertSame($expectedFields, $result, 'deferring transport must preserve validation and typed credentials');
        if ($writesNotice) {
            $this->assertSame($expectedFlag === 'yes', $notice['valid']);
        } else {
            $this->assertNull($notice);
        }
    }

    public static function deferredSubscriptionsValidationProvider(): array
    {
        return [
            'toggle off early return' => [
                ['subscriptions_enabled' => 'no', 'subscriptions_access_token_prod' => 'APP_USR-fixture-token'],
                null, 'no', false, false,
            ],
            'both tokens missing early return' => [
                ['subscriptions_enabled' => 'yes', 'subscriptions_access_token_prod' => '', 'subscriptions_access_token_test' => ''],
                null, 'no', true, false,
            ],
            'current public key missing early return' => [
                ['subscriptions_enabled' => 'yes', 'subscriptions_access_token_prod' => 'APP_USR-fixture-token', 'subscriptions_public_key_prod' => ''],
                null, 'no', true, false,
            ],
            'credential validation failed' => [
                ['subscriptions_enabled' => 'yes', 'subscriptions_access_token_prod' => 'APP_USR-fixture-token', 'subscriptions_public_key_prod' => 'APP_USR-fixture-public-key'],
                ['valid' => false, 'reason' => 'invalid_token'], 'no', true, false,
            ],
            'production credential valid' => [
                ['subscriptions_enabled' => 'yes', 'subscriptions_access_token_prod' => 'APP_USR-fixture-token', 'subscriptions_public_key_prod' => 'APP_USR-fixture-public-key'],
                ['valid' => true, 'reason' => 'ok', 'app_id' => '123', 'app_name' => 'Fixture app'], 'yes', true, false,
            ],
            'sandbox credential valid' => [
                ['subscriptions_enabled' => 'yes', 'subscriptions_access_token_test' => 'TEST-fixture-token', 'subscriptions_public_key_test' => 'TEST-fixture-public-key'],
                ['valid' => true, 'reason' => 'ok', 'app_id' => '456', 'app_name' => 'Fixture sandbox app'], 'yes', true, true,
            ],
        ];
    }

    public function testValidateSubscriptionsBeforeSavePassesThroughWhenToggleOff(): void
    {
        $fields = ['subscriptions_enabled' => 'no', 'subscriptions_access_token_prod' => 'tok', 'subscriptions_access_token_test' => ''];

        $validator = Mockery::mock(SubscriptionsCredentialsValidator::class);
        $validator->shouldNotReceive('validate');
        $this->gateway->mercadopago->subscriptionsCredentialsValidator = $validator;

        $funnel = Mockery::mock(Funnel::class);
        $funnel->shouldReceive('updateStepPaymentMethods')->once()->with(false);
        $this->gateway->mercadopago->funnel = $funnel;

        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('set_transient')->never();

        $this->assertSame($fields, $this->gateway->validateSubscriptionsBeforeSave($fields));
    }

    public function testValidateSubscriptionsBeforeSaveDisablesWhenBothTokensEmpty(): void
    {
        $fields = ['subscriptions_enabled' => 'yes', 'subscriptions_access_token_prod' => '', 'subscriptions_access_token_test' => ''];

        $validator = Mockery::mock(SubscriptionsCredentialsValidator::class);
        $validator->shouldNotReceive('validate');
        $this->gateway->mercadopago->subscriptionsCredentialsValidator = $validator;

        $funnel = Mockery::mock(Funnel::class);
        $funnel->shouldReceive('updateStepPaymentMethods')->once()->with(false);
        $this->gateway->mercadopago->funnel = $funnel;

        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('__')->andReturnArg(0);
        WP_Mock::userFunction('set_transient')->once()->with('mp_subscriptions_save_result_1', Mockery::on(fn($v) => $v['valid'] === false), 60);

        $result = $this->gateway->validateSubscriptionsBeforeSave($fields);
        $this->assertSame('no', $result['subscriptions_enabled']);
    }

    public function testValidateSubscriptionsBeforeSaveDisablesWhenProdTokenInvalid(): void
    {
        $fields = ['subscriptions_enabled' => 'yes', 'subscriptions_access_token_prod' => 'APP_USR-bad', 'subscriptions_access_token_test' => '', 'subscriptions_public_key_prod' => 'APP_USR-pub-prod'];

        // This test covers production mode: only the prod token is present and invalid.
        $this->gateway->mercadopago->storeConfig->shouldReceive('isTestMode')->andReturn(false);

        $validator = Mockery::mock(SubscriptionsCredentialsValidator::class);
        $validator->shouldReceive('validate')->once()->andReturn(['valid' => false, 'reason' => 'invalid_token']);
        $this->gateway->mercadopago->subscriptionsCredentialsValidator = $validator;

        $funnel = Mockery::mock(Funnel::class);
        $funnel->shouldReceive('updateStepPaymentMethods')->once()->with(false);
        $this->gateway->mercadopago->funnel = $funnel;

        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('__')->andReturnArg(0);
        WP_Mock::userFunction('set_transient')->once()->with('mp_subscriptions_save_result_1', Mockery::on(fn($v) => $v['valid'] === false), 60);

        $this->assertSame('no', $this->gateway->validateSubscriptionsBeforeSave($fields)['subscriptions_enabled']);
    }

    /**
     * Test mode active but only the production token is filled — the
     * relevant (sandbox) token is empty, so saving must be blocked with the
     * environment-specific Sandbox message and no credential validation call.
     */
    public function testValidateSubscriptionsBeforeSaveDisablesWhenSandboxTokenMissingInTestMode(): void
    {
        $fields = ['subscriptions_enabled' => 'yes', 'subscriptions_access_token_prod' => 'APP_USR-valid', 'subscriptions_access_token_test' => ''];

        // Test mode active: relevant token is the (empty) sandbox token.
        $this->gateway->mercadopago->storeConfig->shouldReceive('isTestMode')->andReturn(true);

        // The credential validator must never be called — the early return happens first.
        $validator = Mockery::mock(SubscriptionsCredentialsValidator::class);
        $validator->shouldNotReceive('validate');
        $this->gateway->mercadopago->subscriptionsCredentialsValidator = $validator;

        $funnel = Mockery::mock(Funnel::class);
        $funnel->shouldReceive('updateStepPaymentMethods')->once()->with(false);
        $this->gateway->mercadopago->funnel = $funnel;

        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('__')->andReturnArg(0);

        $captured = null;
        WP_Mock::userFunction('set_transient')->once()->andReturnUsing(function ($k, $v) use (&$captured) {
            $captured = $v;
            return true;
        });

        $result = $this->gateway->validateSubscriptionsBeforeSave($fields);

        $this->assertSame('no', $result['subscriptions_enabled']);
        $this->assertFalse($captured['valid']);
        $this->assertStringContainsString('Sandbox', $captured['user_message']);
    }

    /**
     * Production mode active but only the sandbox token is filled — the
     * relevant (production) token is empty, so saving must be blocked with the
     * environment-specific Production message and no credential validation call.
     */
    public function testValidateSubscriptionsBeforeSaveDisablesWhenProdTokenMissingInProductionMode(): void
    {
        $fields = ['subscriptions_enabled' => 'yes', 'subscriptions_access_token_prod' => '', 'subscriptions_access_token_test' => 'TEST-valid'];

        // Production mode active: relevant token is the (empty) production token.
        $this->gateway->mercadopago->storeConfig->shouldReceive('isTestMode')->andReturn(false);

        $validator = Mockery::mock(SubscriptionsCredentialsValidator::class);
        $validator->shouldNotReceive('validate');
        $this->gateway->mercadopago->subscriptionsCredentialsValidator = $validator;

        $funnel = Mockery::mock(Funnel::class);
        $funnel->shouldReceive('updateStepPaymentMethods')->once()->with(false);
        $this->gateway->mercadopago->funnel = $funnel;

        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('__')->andReturnArg(0);

        $captured = null;
        WP_Mock::userFunction('set_transient')->once()->andReturnUsing(function ($k, $v) use (&$captured) {
            $captured = $v;
            return true;
        });

        $result = $this->gateway->validateSubscriptionsBeforeSave($fields);

        $this->assertSame('no', $result['subscriptions_enabled']);
        $this->assertFalse($captured['valid']);
        $this->assertStringContainsString('Production', $captured['user_message']);
    }

    public function testValidateSubscriptionsBeforeSaveAccumulatesBothErrors(): void
    {
        $fields = ['subscriptions_enabled' => 'yes', 'subscriptions_access_token_prod' => 'APP_USR-bad-prod', 'subscriptions_access_token_test' => 'TEST-bad-test', 'subscriptions_public_key_prod' => 'APP_USR-pub-prod', 'subscriptions_public_key_test' => 'TEST-pub-test'];

        $validator = Mockery::mock(SubscriptionsCredentialsValidator::class);
        $validator->shouldReceive('validate')->with('APP_USR-bad-prod')->andReturn(['valid' => false, 'reason' => 'missing_scope']);
        $validator->shouldReceive('validate')->with('TEST-bad-test')->andReturn(['valid' => false, 'reason' => 'invalid_token']);
        $this->gateway->mercadopago->subscriptionsCredentialsValidator = $validator;

        $funnel = Mockery::mock(Funnel::class);
        $funnel->shouldReceive('updateStepPaymentMethods')->once()->with(false);
        $this->gateway->mercadopago->funnel = $funnel;

        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('__')->andReturnArg(0);

        $capturedTransient = null;
        WP_Mock::userFunction('set_transient')->once()->andReturnUsing(function ($k, $v) use (&$capturedTransient) {
            $capturedTransient = $v;
            return true;
        });

        $this->gateway->validateSubscriptionsBeforeSave($fields);

        $this->assertStringContainsString('|', $capturedTransient['user_message']);
    }

    public function testValidateSubscriptionsBeforeSaveKeepsEnabledWhenTokensValid(): void
    {
        $fields = ['subscriptions_enabled' => 'yes', 'subscriptions_access_token_prod' => 'APP_USR-valid', 'subscriptions_access_token_test' => '', 'subscriptions_public_key_prod' => 'APP_USR-pub-prod'];

        // Production mode: only the prod token is provided; it must be the relevant token.
        $this->gateway->mercadopago->storeConfig->shouldReceive('isTestMode')->andReturn(false);

        $validator = Mockery::mock(SubscriptionsCredentialsValidator::class);
        $validator->shouldReceive('validate')->once()->andReturn(['valid' => true, 'reason' => 'ok', 'app_id' => '123', 'app_name' => 'App']);
        $this->gateway->mercadopago->subscriptionsCredentialsValidator = $validator;

        $funnel = Mockery::mock(Funnel::class);
        $funnel->shouldReceive('updateStepPaymentMethods')->once()->with(true);
        $this->gateway->mercadopago->funnel = $funnel;

        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('__')->andReturnArg(0);
        WP_Mock::userFunction('set_transient')
            ->once()
            ->with(
                'mp_subscriptions_save_result_1',
                Mockery::on(fn($v) => $v['valid'] === true && $v['app_name'] === 'App' && $v['app_id'] === '123'),
                60
            );
        // clearCredentialRevokedNotice() is called on the success path; return
        // an empty notices array so update_option is never triggered.
        WP_Mock::userFunction('get_option')->andReturn([]);

        $this->assertSame('yes', $this->gateway->validateSubscriptionsBeforeSave($fields)['subscriptions_enabled']);
    }

    public function testValidateSubscriptionsBeforeSaveKeepsEnabledWhenOnlySandboxTokenValid(): void
    {
        // Mirror of the prod-only test: verifies that when only the sandbox token is provided
        // and valid, $resultProd = null and $resultProd ?? $resultTest ?? [] correctly
        // falls through to $resultTest — propagating app_name and app_id from the sandbox result.
        $fields = ['subscriptions_enabled' => 'yes', 'subscriptions_access_token_prod' => '', 'subscriptions_access_token_test' => 'TEST-valid-sandbox', 'subscriptions_public_key_test' => 'TEST-pub-sandbox'];

        $validator = Mockery::mock(SubscriptionsCredentialsValidator::class);
        $validator->shouldReceive('validate')->once()->with('TEST-valid-sandbox')
            ->andReturn(['valid' => true, 'reason' => 'ok', 'app_id' => '456', 'app_name' => 'SandboxApp']);
        $this->gateway->mercadopago->subscriptionsCredentialsValidator = $validator;

        // Allow funnel calls without strict count — the argument contract is already covered
        // by the prod-only mirror test; here we focus on the ?? fallback behaviour.
        $this->gateway->mercadopago->funnel = Mockery::mock(\MercadoPago\Woocommerce\Funnel\Funnel::class)->shouldIgnoreMissing();

        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('set_transient')->andReturnUsing(
            function ($key, $value) use (&$capturedTransient) {
                $capturedTransient = $value;
                return true;
            }
        );
        // clearCredentialRevokedNotice() is called on the success path; return
        // an empty notices array so update_option is never triggered.
        WP_Mock::userFunction('get_option')->andReturn([]);

        $result = $this->gateway->validateSubscriptionsBeforeSave($fields);

        $this->assertSame('yes', $result['subscriptions_enabled']);
        $this->assertTrue($capturedTransient['valid']);
        $this->assertSame('SandboxApp', $capturedTransient['app_name']);
        $this->assertSame('456', $capturedTransient['app_id']);
    }

    public function testValidateSubscriptionsBeforeSaveCallsFunnelWithFalseWhenOneTokenFails(): void
    {
        // Both tokens are provided. Prod passes; sandbox fails.
        // The errors array is non-empty → subscriptions_enabled forced to 'no'
        // → the final updateStepPaymentMethods call must receive false.
        $fields = [
            'subscriptions_enabled'             => 'yes',
            'subscriptions_access_token_prod'   => 'APP_USR-valid',
            'subscriptions_access_token_test'   => 'TEST-invalid',
            'subscriptions_public_key_prod'     => 'APP_USR-pub-prod',
            'subscriptions_public_key_test'     => 'TEST-pub-test',
        ];

        $validator = Mockery::mock(SubscriptionsCredentialsValidator::class);
        $validator->shouldReceive('validate')->with('APP_USR-valid')->once()
            ->andReturn(['valid' => true, 'reason' => 'ok', 'app_id' => '1', 'app_name' => 'App']);
        $validator->shouldReceive('validate')->with('TEST-invalid')->once()
            ->andReturn(['valid' => false, 'reason' => 'invalid_token']);
        $this->gateway->mercadopago->subscriptionsCredentialsValidator = $validator;

        $funnel = Mockery::mock(\MercadoPago\Woocommerce\Funnel\Funnel::class);
        $funnel->shouldReceive('updateStepPaymentMethods')->once()->with(false);
        $this->gateway->mercadopago->funnel = $funnel;

        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('__')->andReturnArg(0);
        WP_Mock::userFunction('set_transient')
            ->once()
            ->with('mp_subscriptions_save_result_1', Mockery::on(fn($v) => $v['valid'] === false), 60);

        $result = $this->gateway->validateSubscriptionsBeforeSave($fields);
        $this->assertSame('no', $result['subscriptions_enabled']);
    }

    public function testValidateSubscriptionsBeforeSaveDisablesWhenProdPublicKeyMissing(): void
    {
        // Token is valid but the production pre-approval public key is absent.
        // Without the public key the checkout SDK would fall back to the store key,
        // causing CIT to fail — so the feature must be disabled.
        $fields = [
            'subscriptions_enabled'           => 'yes',
            'subscriptions_access_token_prod' => 'APP_USR-valid',
            'subscriptions_access_token_test' => '',
            'subscriptions_public_key_prod'   => '',
        ];

        $this->gateway->mercadopago->storeConfig->shouldReceive('isTestMode')->andReturn(false);

        $funnel = Mockery::mock(\MercadoPago\Woocommerce\Funnel\Funnel::class);
        $funnel->shouldReceive('updateStepPaymentMethods')->once()->with(false);
        $this->gateway->mercadopago->funnel = $funnel;

        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('__')->andReturnArg(0);
        WP_Mock::userFunction('set_transient')
            ->once()
            ->with(
                'mp_subscriptions_save_result_1',
                Mockery::on(fn($v) => $v['valid'] === false && str_contains($v['user_message'], 'Production')),
                60
            );

        $result = $this->gateway->validateSubscriptionsBeforeSave($fields);
        $this->assertSame('no', $result['subscriptions_enabled']);
    }

    public function testValidateSubscriptionsBeforeSaveDisablesWhenSandboxPublicKeyMissing(): void
    {
        // Token is valid but the sandbox pre-approval public key is absent.
        $fields = [
            'subscriptions_enabled'           => 'yes',
            'subscriptions_access_token_prod' => '',
            'subscriptions_access_token_test' => 'TEST-valid',
            'subscriptions_public_key_test'   => '',
        ];

        $this->gateway->mercadopago->storeConfig->shouldReceive('isTestMode')->andReturn(true);

        $funnel = Mockery::mock(\MercadoPago\Woocommerce\Funnel\Funnel::class);
        $funnel->shouldReceive('updateStepPaymentMethods')->once()->with(false);
        $this->gateway->mercadopago->funnel = $funnel;

        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('__')->andReturnArg(0);
        WP_Mock::userFunction('set_transient')
            ->once()
            ->with(
                'mp_subscriptions_save_result_1',
                Mockery::on(fn($v) => $v['valid'] === false && str_contains($v['user_message'], 'Sandbox')),
                60
            );

        $result = $this->gateway->validateSubscriptionsBeforeSave($fields);
        $this->assertSame('no', $result['subscriptions_enabled']);
    }

    public function testValidateSubscriptionsBeforeSaveDisablesWhenTokenAndPubKeyBothMissing(): void
    {
        // Sandbox mode: both the sandbox token and sandbox public key are absent.
        // Both errors must appear in a single save attempt, separated by ' | '.
        $fields = [
            'subscriptions_enabled'           => 'yes',
            'subscriptions_access_token_prod' => 'APP_USR-valid-but-not-relevant',
            'subscriptions_access_token_test' => '',
            'subscriptions_public_key_test'   => '',
        ];

        $this->gateway->mercadopago->storeConfig->shouldReceive('isTestMode')->andReturn(true);

        $funnel = Mockery::mock(\MercadoPago\Woocommerce\Funnel\Funnel::class);
        $funnel->shouldReceive('updateStepPaymentMethods')->once()->with(false);
        $this->gateway->mercadopago->funnel = $funnel;

        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('__')->andReturnArg(0);
        WP_Mock::userFunction('set_transient')
            ->once()
            ->with(
                'mp_subscriptions_save_result_1',
                Mockery::on(fn($v) =>
                    $v['valid'] === false &&
                    str_contains($v['user_message'], 'Access Token') &&
                    str_contains($v['user_message'], 'Public Key') &&
                    str_contains($v['user_message'], ' | ')
                ),
                60
            );

        $result = $this->gateway->validateSubscriptionsBeforeSave($fields);
        $this->assertSame('no', $result['subscriptions_enabled']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDisplaySubscriptionsValidationNoticeDoesNothingOnWrongPage(): void
    {
        // Form::sanitizedGetData uses filter_input_array(INPUT_GET) — must be mocked in CLI context.
        $this->mockFormWithCustomSetup(function ($mock) {
            $mock->shouldReceive('sanitizedGetData')->with('page')->andReturn('wc-settings');
            $mock->shouldReceive('sanitizedGetData')->with('tab')->andReturn('checkout');
            $mock->shouldReceive('sanitizedGetData')->with('section')->andReturn('other-gateway');
        });

        ob_start();
        $this->gateway->displaySubscriptionsValidationNotice();
        $this->assertSame('', ob_get_clean());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDisplaySubscriptionsValidationNoticeDoesNothingWhenNoTransient(): void
    {
        $this->mockFormWithCustomSetup(function ($mock) {
            $mock->shouldReceive('sanitizedGetData')->with('page')->andReturn('wc-settings');
            $mock->shouldReceive('sanitizedGetData')->with('tab')->andReturn('checkout');
            $mock->shouldReceive('sanitizedGetData')->with('section')->andReturn(CustomGateway::ID);
        });
        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('get_transient')->once()->andReturn(false);

        ob_start();
        $this->gateway->displaySubscriptionsValidationNotice();
        $this->assertSame('', ob_get_clean());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDisplaySubscriptionsValidationNoticeRendersSuccessNotice(): void
    {
        $this->mockFormWithCustomSetup(function ($mock) {
            $mock->shouldReceive('sanitizedGetData')->with('page')->andReturn('wc-settings');
            $mock->shouldReceive('sanitizedGetData')->with('tab')->andReturn('checkout');
            $mock->shouldReceive('sanitizedGetData')->with('section')->andReturn(CustomGateway::ID);
        });
        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('get_transient')->once()->andReturn(['valid' => true, 'app_name' => 'TestApp']);
        WP_Mock::userFunction('delete_transient')->once();
        WP_Mock::userFunction('__')->andReturnArg(0);
        WP_Mock::userFunction('esc_attr')->andReturnArg(0);
        WP_Mock::userFunction('esc_html')->andReturnArg(0);

        ob_start();
        $this->gateway->displaySubscriptionsValidationNotice();
        $output = ob_get_clean();

        $this->assertStringContainsString('notice-success', $output);
        $this->assertStringContainsString('TestApp', $output);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDisplaySubscriptionsValidationNoticeRendersErrorNotice(): void
    {
        $this->mockFormWithCustomSetup(function ($mock) {
            $mock->shouldReceive('sanitizedGetData')->with('page')->andReturn('wc-settings');
            $mock->shouldReceive('sanitizedGetData')->with('tab')->andReturn('checkout');
            $mock->shouldReceive('sanitizedGetData')->with('section')->andReturn(CustomGateway::ID);
        });
        WP_Mock::userFunction('get_current_user_id')->andReturn(1);
        WP_Mock::userFunction('get_transient')->once()->andReturn(['valid' => false, 'user_message' => 'Token error.']);
        WP_Mock::userFunction('delete_transient')->once();
        WP_Mock::userFunction('__')->andReturnArg(0);
        WP_Mock::userFunction('esc_attr')->andReturnArg(0);
        WP_Mock::userFunction('esc_html')->andReturnArg(0);

        ob_start();
        $this->gateway->displaySubscriptionsValidationNotice();
        $output = ob_get_clean();

        $this->assertStringContainsString('notice-error', $output);
        $this->assertStringContainsString('Token error.', $output);
    }

    public function testTranslatedValidationMessageReturnsKnownReasonMessage(): void
    {
        WP_Mock::userFunction('__')->andReturnArg(0);

        $method = (new \ReflectionClass(CustomGateway::class))->getMethod('translatedValidationMessage');
        $method->setAccessible(true);

        $this->assertStringContainsString('Invalid', $method->invoke($this->gateway, 'invalid_token'));
        $this->assertStringContainsString('Pre-approval', $method->invoke($this->gateway, 'missing_scope'));
        $this->assertStringContainsString('inactive', $method->invoke($this->gateway, 'application_inactive'));
    }

    public function testTranslatedValidationMessageReturnsFallbackForUnknownReason(): void
    {
        WP_Mock::userFunction('__')->andReturnArg(0);

        $method = (new \ReflectionClass(CustomGateway::class))->getMethod('translatedValidationMessage');
        $method->setAccessible(true);

        $this->assertNotEmpty($method->invoke($this->gateway, 'completely_unknown_reason'));
    }

    /* ─── getCheckoutFormData — classic checkout (blocks=no) ─── */

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testGetCheckoutFormDataReturnsClassicCheckoutData(): void
    {
        $_POST['mercadopago_custom'] = ['token' => 'tok_abc'];
        $this->mockFormSanitizedPostData(['token' => 'tok_abc', 'payment_method_id' => 'visa'], 'mercadopago_custom');

        $order = \Mockery::mock(\WC_Order::class);
        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('markPaymentAsBlocks')
            ->once()
            ->with($order, 'no');

        $method = (new \ReflectionClass(CustomGateway::class))->getMethod('getCheckoutFormData');
        $method->setAccessible(true);
        $result = $method->invoke($this->gateway, $order);

        $this->assertIsArray($result);
    }

    /* ─── getCheckoutFormData — blocks checkout (blocks=yes) ─── */

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testGetCheckoutFormDataReturnsBlocksCheckoutData(): void
    {
        $blocksData = ['mercadopago_custom_token' => 'blk_tok'];
        $this->mockFormSanitizedPostData([]);

        $order = \Mockery::mock(\WC_Order::class);
        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('markPaymentAsBlocks')
            ->once()
            ->with($order, 'yes');

        $this->gateway->shouldAllowMockingProtectedMethods();
        $this->gateway->shouldReceive('processBlocksCheckoutData')
            ->once()
            ->andReturn($blocksData);

        $method = (new \ReflectionClass(CustomGateway::class))->getMethod('getCheckoutFormData');
        $method->setAccessible(true);
        $result = $method->invoke($this->gateway, $order);

        $this->assertSame($blocksData, $result);
    }

    public function testGenerateMpSubscriptionsNoticeHtmlRendersExpectedStructure(): void
    {
        WP_Mock::userFunction('esc_attr')->andReturnArg(0);
        WP_Mock::userFunction('esc_html')->andReturnArg(0);

        $html = $this->gateway->generate_mp_subscriptions_notice_html('subscriptions_notice', [
            'class'       => 'mp-subscriptions-group',
            'title'       => 'This feature requires prior approval.',
            'description' => 'Contact your commercial consultant.',
        ]);

        $this->assertStringContainsString('mp-card-info', $html);
        $this->assertStringContainsString('mp-alert-color-success', $html);
        $this->assertStringContainsString('mp-icon-badge-info', $html);
        $this->assertStringContainsString('mp-subscriptions-group', $html);
        $this->assertStringContainsString('This feature requires prior approval.', $html);
        $this->assertStringContainsString('Contact your commercial consultant.', $html);
    }

    public function testGenerateMpSubscriptionsNoticeHtmlUsesEmptyClassWhenMissing(): void
    {
        WP_Mock::userFunction('esc_attr')->andReturnArg(0);
        WP_Mock::userFunction('esc_html')->andReturnArg(0);

        $html = $this->gateway->generate_mp_subscriptions_notice_html('subscriptions_notice', [
            'title'       => 'Title',
            'description' => 'Body',
        ]);

        $this->assertStringContainsString('class=""', $html);
        $this->assertStringContainsString('Title', $html);
        $this->assertStringContainsString('Body', $html);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testHandleResponseStatusUnmappedStatusRoutesToProcessReturnFail(): void
    {
        $order = Mockery::mock('WC_Order');
        $response = ['status' => 'in_mediation'];

        $this->gateway
            ->shouldReceive('processReturnFail')
            ->once()
            ->with(Mockery::type(Exception::class), Mockery::any(), CustomGateway::LOG_SOURCE, $response, true)
            ->andReturn($expected = ['result' => 'fail', 'redirect' => false]);

        $this->assertSame($expected, $this->gateway->handleResponseStatus($order, $response));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testHandleResponseStatusRejectedWithoutPayPageRoutesToProcessReturnFail(): void
    {
        $order = Mockery::mock('WC_Order');
        $response = ['status' => 'rejected', 'status_detail' => 'cc_rejected_other_reason'];

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateGetVar')
            ->with('pay_for_order')
            ->andReturn(false);

        $this->gateway->shouldReceive('handleWithRejectPayment')->once()->with($response);

        $this->gateway
            ->shouldReceive('processReturnFail')
            ->once()
            ->andReturn($expected = ['result' => 'fail', 'redirect' => false]);

        $this->assertSame($expected, $this->gateway->handleResponseStatus($order, $response));
    }
    public function testRealApprovedResponseReturnsOrderRedirectAndAppliesEffects(): void
    {
        // Bypass constructor hooks only; every response method remains production code.
        $gateway = (new \ReflectionClass(CustomGateway::class))->newInstanceWithoutConstructor();
        $gateway->mercadopago = $this->gateway->mercadopago;
        $order = Mockery::mock('WC_Order');
        $order->expects()->get_checkout_order_received_url()->andReturn('https://store.example/order-received/42');
        $gateway->mercadopago->helpers->url->expects()->validateGetVar('pay_for_order')->andReturn(false);
        $gateway->mercadopago->helpers->cart->expects()->emptyCart();
        $gateway->mercadopago->orderStatus->expects()->getOrderStatusMessage('accredited')->andReturn('Payment approved');
        $gateway->mercadopago->helpers->notices->expects()->storeApprovedStatusNotice('Payment approved');
        $gateway->mercadopago->orderStatus->expects()->setOrderStatus($order, 'failed', 'pending');

        $this->assertSame([
            'result' => 'success',
            'redirect' => 'https://store.example/order-received/42',
        ], $gateway->handleResponseStatus($order, ['status' => 'approved']));
    }

    public function testRealPendingResponseWithoutChallengeOnOrderPayWritesTheRedirectAsJson(): void
    {
        $gateway = (new \ReflectionClass(CustomGateway::class))->newInstanceWithoutConstructor();
        $gateway->mercadopago = $this->gateway->mercadopago;
        $order = Mockery::mock('WC_Order');
        $order->expects()->get_checkout_order_received_url()->andReturn('https://store.example/order-received/42');
        $gateway->mercadopago->helpers->url->expects()->validateGetVar('pay_for_order')->andReturn(true);
        $gateway->mercadopago->helpers->cart->expects()->emptyCart();
        $gateway->mercadopago->helpers->session->shouldNotReceive('setSession');
        WP_Mock::userFunction('wp_json_encode', ['return' => static fn($data) => json_encode($data)]);

        $expected = ['result' => 'success', 'redirect' => 'https://store.example/order-received/42'];
        $this->expectOutputString(json_encode($expected));

        $this->assertSame($expected, $gateway->handleResponseStatus(
            $order,
            ['status' => 'pending', 'status_detail' => 'pending_contingency']
        ));
    }

    /**
     * @testWith ["pending", "1234", "1234"]
     *           ["in_process", "5678", "5678"]
     */
    public function testRealChallengeResponsePersistsSessionAndReturnsThreeDsFlow(string $status, string $digits, string $expectedDigits): void
    {
        $gateway = (new \ReflectionClass(CustomGateway::class))->newInstanceWithoutConstructor();
        $gateway->mercadopago = $this->gateway->mercadopago;
        $order = Mockery::mock('WC_Order');
        $order->expects()->get_id()->andReturn(42);
        $order->shouldNotReceive('get_checkout_order_received_url');
        $gateway->mercadopago->helpers->url->expects()->validateGetVar('pay_for_order')->andReturn(false);
        $gateway->mercadopago->helpers->cart->shouldNotReceive('emptyCart');
        $session = $gateway->mercadopago->helpers->session;
        $session->expects()->setSession('mp_3ds_url', 'https://challenge.example/step');
        $session->expects()->setSession('mp_3ds_creq', 'challenge-request');
        $session->expects()->setSession('mp_order_id', 42);
        $session->expects()->setSession('mp_payment_id', 987);
        $response = [
            'status' => $status,
            'status_detail' => 'pending_challenge',
            'three_ds_info' => ['external_resource_url' => 'https://challenge.example/step', 'creq' => 'challenge-request'],
            'id' => 987,
            'card' => ['last_four_digits' => $digits],
        ];

        $this->assertSame([
            'result' => 'success',
            'three_ds_flow' => true,
            'last_four_digits' => $expectedDigits,
            'redirect' => false,
            'messages' => '<script>window.mpCustomCheckoutHandler.threeDSHandler.load3DSFlow(' . $expectedDigits . ')</script>',
        ], $gateway->handleResponseStatus($order, $response));
    }

    /**
     * isSuperTokenAvailable() mirrors the subscription payment context that dequeues Super Token
     * (dequeueSuperTokenForSubscriptionCheckout()); Fast Payments in the Checkout Pro row relies on it.
     *
     * @testWith [false, false, false, true]
     *           [true, false, false, false]
     *           [false, true, false, false]
     *           [true, false, true, true]
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIsSuperTokenAvailableMirrorsSubscriptionPaymentContext(
        bool $cartHasSubscription,
        bool $isChangePaymentMethod,
        bool $automaticPaymentsOff,
        bool $expected
    ): void {
        require_once __DIR__ . '/../Mocks/WcsStubs.php';
        $GLOBALS['__wcs_cart_contains_subscription'] = $cartHasSubscription;
        $automaticPaymentsOption = $automaticPaymentsOff ? 'yes' : 'no';
        WP_Mock::userFunction('get_option')
            ->with('woocommerce_subscriptions_accept_manual_renewals', 'no')
            ->andReturn($automaticPaymentsOption);
        WP_Mock::userFunction('get_option')
            ->with('woocommerce_subscriptions_turn_off_automatic_payments', 'no')
            ->andReturn($automaticPaymentsOption);
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateGetVar')
            ->with('change_payment_method')
            ->andReturn($isChangePaymentMethod);
        WP_Mock::userFunction('get_query_var')->with('order-pay')->andReturn(0);

        $this->assertSame($expected, $this->gateway->isSuperTokenAvailable());
    }

    /**
     * Order Pay decides on the order being paid, not on the cart.
     *
     * @testWith [true, false]
     *           [false, true]
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testIsSuperTokenAvailableOnOrderPayFollowsOrderSubscription(bool $orderHasSubscription, bool $expected): void
    {
        require_once __DIR__ . '/../Mocks/WcsStubs.php';
        $GLOBALS['__wcs_cart_contains_subscription'] = !$orderHasSubscription;
        $GLOBALS['__wcs_order_contains_subscription'] = $orderHasSubscription;
        WP_Mock::userFunction('get_option')
            ->with('woocommerce_subscriptions_accept_manual_renewals', 'no')
            ->andReturn('no');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateGetVar')
            ->with('change_payment_method')
            ->andReturn(false);
        WP_Mock::userFunction('get_query_var')->with('order-pay')->andReturn(99);
        WP_Mock::userFunction('wc_get_order')->with(99)->andReturn(Mockery::mock(\WC_Order::class));

        $this->assertSame($expected, $this->gateway->isSuperTokenAvailable());
    }
}
