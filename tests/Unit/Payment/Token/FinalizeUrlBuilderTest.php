<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\Payment\Token;

use Mollie\Shopware\Component\Payment\Token\FinalizeUrlBuilder;
use Mollie\Shopware\Component\Payment\Token\PaymentTokenException;
use Mollie\Shopware\Unit\Fake\FakeTokenFactory;
use Mollie\Shopware\Unit\Mollie\Fake\FakeRouteBuilder;
use Mollie\Shopware\Unit\Payment\Token\Fake\FakePaymentTokenGenerator;
use Mollie\Shopware\Unit\Payment\Token\Fake\FakePaymentTokenLifecycle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Feature;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;

#[CoversClass(FinalizeUrlBuilder::class)]
final class FinalizeUrlBuilderTest extends TestCase
{
    private const NEXT_MAJOR_ENV = 'V6_8_0_0';

    private ?FakeTokenFactory $tokenFactory;

    private ?FakePaymentTokenGenerator $paymentTokenGenerator;

    private ?FakePaymentTokenLifecycle $paymentTokenLifecycle;

    private SystemConfigService $systemConfigService;

    /**
     * @var array<string, mixed>
     */
    private array $server = [];

    /**
     * @var array<string, mixed>
     */
    private array $env = [];

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->env = $_ENV;
        unset($_SERVER[self::NEXT_MAJOR_ENV], $_ENV[self::NEXT_MAJOR_ENV], $_SERVER['v6_8_0_0'], $_ENV['v6_8_0_0'], $_SERVER['FEATURE_ALL'], $_ENV['FEATURE_ALL']);
        Feature::resetRegisteredFeatures();

        $this->tokenFactory = new FakeTokenFactory();
        $this->paymentTokenGenerator = new FakePaymentTokenGenerator();
        $this->paymentTokenLifecycle = new FakePaymentTokenLifecycle();
        $this->systemConfigService = new StaticSystemConfigService();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_ENV = $this->env;
        Feature::resetRegisteredFeatures();
    }

    // ------------------------------------------------------ JWTFactoryV2 (< 6.8)

    /**
     * Until 6.8 Shopware's finalize only reads tokens of JWTFactoryV2, even where the new generator
     * already exists.
     */
    public function testTheTokenFactoryIssuesTheTokenBefore68(): void
    {
        $finalizeUrl = $this->build();

        $this->assertSame('https://shop.test/payment/finalize-transaction?_sw_payment_token=generated-token', $finalizeUrl);
        $this->assertSame([], $this->paymentTokenLifecycle?->getAddedTokens());
    }

    public function testTheTokenIsIssuedForTheTransactionAndItsPaymentMethod(): void
    {
        $this->build();

        $tokenStruct = $this->tokenFactory?->getLastTokenStruct();
        $this->assertSame('transaction-1', $tokenStruct?->getTransactionId());
        $this->assertSame('payment-method-1', $tokenStruct?->getPaymentMethodId());
    }

    public function testTheTokenCarriesTheFinishAndErrorUrl(): void
    {
        $this->build();

        $tokenStruct = $this->tokenFactory?->getLastTokenStruct();
        $this->assertSame('https://shop.test/finish', $tokenStruct?->getFinishUrl());
        $this->assertSame('https://shop.test/error', $tokenStruct?->getErrorUrl());
    }

    /**
     * Shopware configures the finalize window in minutes; the token wants seconds.
     */
    public function testTheConfiguredFinalizeWindowIsConvertedToSeconds(): void
    {
        $this->systemConfigService = new StaticSystemConfigService([
            'sales-channel-1' => ['core.cart.paymentFinalizeTransactionTime' => 45],
        ]);

        $this->build();

        $this->assertSame(2700, $this->tokenFactory?->getLastTokenStruct()->getExpires());
    }

    public function testTheTokenLifetimeIsLeftToShopwareWhenItIsNotConfigured(): void
    {
        $this->build();

        // TokenStruct falls back to 1800 seconds when it is handed no lifetime.
        $this->assertSame(1800, $this->tokenFactory?->getLastTokenStruct()->getExpires());
    }

    /**
     * Shopware 6.5 up to 6.7.4 has no PaymentTokenGenerator at all.
     */
    public function testTheTokenFactoryIsUsedWithoutTheNewGenerator(): void
    {
        $this->paymentTokenGenerator = null;
        $this->paymentTokenLifecycle = null;

        $finalizeUrl = $this->build();

        $this->assertSame('https://shop.test/payment/finalize-transaction?_sw_payment_token=generated-token', $finalizeUrl);
    }

    /**
     * Shopware 6.7.0 up to 6.7.4 with the next major flag: there is no generator yet, so Shopware
     * still issues tokens with JWTFactoryV2.
     */
    public function testTheTokenFactoryIsUsedWithTheNextMajorFlagButWithoutTheNewGenerator(): void
    {
        $_SERVER[self::NEXT_MAJOR_ENV] = '1';
        $this->paymentTokenGenerator = null;
        $this->paymentTokenLifecycle = null;

        $finalizeUrl = $this->build();

        $this->assertSame('https://shop.test/payment/finalize-transaction?_sw_payment_token=generated-token', $finalizeUrl);
    }

    // ------------------------------------------------ PaymentTokenGenerator (6.8)

    public function testTheNewGeneratorIssuesTheTokenWithTheNextMajorFlag(): void
    {
        $_SERVER[self::NEXT_MAJOR_ENV] = '1';

        $finalizeUrl = $this->build();

        $this->assertSame('https://shop.test/payment/finalize-transaction?_sw_payment_token=generated-payment-token', $finalizeUrl);
    }

    /**
     * Shopware 6.8 removes JWTFactoryV2, so the service is missing.
     */
    public function testTheNewGeneratorIssuesTheTokenWithoutTheTokenFactory(): void
    {
        $this->tokenFactory = null;

        $finalizeUrl = $this->build();

        $this->assertSame('https://shop.test/payment/finalize-transaction?_sw_payment_token=generated-payment-token', $finalizeUrl);
    }

    public function testTheNewTokenCarriesTransactionSalesChannelAndUrls(): void
    {
        $this->tokenFactory = null;

        $this->build();

        $paymentToken = $this->paymentTokenGenerator?->getLastPaymentToken();
        $this->assertSame('transaction-1', $paymentToken?->transactionId);
        $this->assertSame('payment-method-1', $paymentToken?->paymentMethodId);
        $this->assertSame('sales-channel-1', $paymentToken?->salesChannelId);
        $this->assertSame('https://shop.test/finish', $paymentToken?->finishUrl);
        $this->assertSame('https://shop.test/error', $paymentToken?->errorUrl);
    }

    /**
     * Like Shopware's PaymentProcessor, the token is registered so finalize accepts it once.
     */
    public function testTheNewTokenIsRegistered(): void
    {
        $this->tokenFactory = null;

        $this->build();

        $addedTokens = $this->paymentTokenLifecycle?->getAddedTokens() ?? [];
        $this->assertCount(1, $addedTokens);
        $this->assertSame('token-id-1', $addedTokens[0]['tokenId']);
    }

    public function testANewTokenWithoutIdIsRejected(): void
    {
        $this->tokenFactory = null;
        $this->paymentTokenGenerator = new FakePaymentTokenGenerator(assignTokenId: false);

        $this->expectException(PaymentTokenException::class);

        $this->build();
    }

    public function testNoTokenCanBeIssuedWithoutAnyTokenService(): void
    {
        $this->tokenFactory = null;
        $this->paymentTokenGenerator = null;

        $this->expectException(PaymentTokenException::class);

        $this->build();
    }

    private function build(): string
    {
        $builder = new FinalizeUrlBuilder(
            $this->systemConfigService,
            new FakeRouteBuilder(),
            $this->tokenFactory,
            $this->paymentTokenGenerator,
            $this->paymentTokenLifecycle,
        );

        $transaction = new OrderTransactionEntity();
        $transaction->setId('transaction-1');
        $transaction->setPaymentMethodId('payment-method-1');

        return $builder->build($transaction, 'sales-channel-1', 'https://shop.test/finish', 'https://shop.test/error');
    }
}
