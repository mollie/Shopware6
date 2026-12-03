<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\Payment\Token;

use Mollie\Shopware\Component\Payment\Token\PaymentTokenRepository;
use Mollie\Shopware\Unit\Fake\FakeConnection;
use Mollie\Shopware\Unit\Fake\FakeTokenFactory;
use Mollie\Shopware\Unit\Payment\Token\Fake\FakePaymentTokenGenerator;
use Mollie\Shopware\Unit\Payment\Token\Fake\FakePaymentTokenLifecycle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Feature;

#[CoversClass(PaymentTokenRepository::class)]
final class PaymentTokenRepositoryTest extends TestCase
{
    private const TOKEN = 'a-shopware-finalize-token';

    /** @var array<string, mixed> */
    private array $server = [];

    /** @var array<string, mixed> */
    private array $env = [];

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->env = $_ENV;

        Feature::resetRegisteredFeatures();
        unset($_SERVER['V6_8_0_0'], $_ENV['V6_8_0_0'], $_SERVER['v6_8_0_0'], $_ENV['v6_8_0_0'], $_SERVER['FEATURE_ALL'], $_ENV['FEATURE_ALL'], $_SERVER['REPEATED_PAYMENT_FINALIZE'], $_ENV['REPEATED_PAYMENT_FINALIZE'], $_SERVER['repeated_payment_finalize'], $_ENV['repeated_payment_finalize']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_ENV = $this->env;

        Feature::resetRegisteredFeatures();
    }

    // ------------------------------------------------------ JWTFactoryV2 (< 6.8)

    public function testTokenIsConsumedWhenItsRowIsGone(): void
    {
        $connection = new FakeConnection();

        $this->assertTrue((new PaymentTokenRepository($connection))->isConsumed(self::TOKEN));
    }

    public function testTokenIsStillValidWhileItsRowExists(): void
    {
        $connection = new FakeConnection();
        $connection->withSingleValue(1);

        $this->assertFalse((new PaymentTokenRepository($connection))->isConsumed(self::TOKEN));
    }

    public function testLookupUsesThePaymentTokenTable(): void
    {
        $connection = new FakeConnection();

        (new PaymentTokenRepository($connection))->isConsumed(self::TOKEN);

        $this->assertStringContainsString('FROM payment_token WHERE token = :token', $connection->getFetchedStatements()[0]);
    }

    /**
     * Until 6.8 Shopware issues tokens with JWTFactoryV2 even where the new generator exists, so
     * they are looked up by their hash.
     */
    public function testATokenOfTheTokenFactoryIsLookedUpByItsHashBefore68(): void
    {
        $connection = new FakeConnection();
        $connection->withSingleValue(1);
        $repository = new PaymentTokenRepository($connection, new FakeTokenFactory(), new FakePaymentTokenGenerator(), new FakePaymentTokenLifecycle());

        $this->assertFalse($repository->isConsumed(self::TOKEN));
        $this->assertCount(1, $connection->getFetchedStatements());
    }

    /**
     * With repeated finalize JWTFactoryV2 keeps the row and only marks it as consumed.
     */
    public function testATokenMarkedAsConsumedIsConsumedWithRepeatedFinalize(): void
    {
        $_SERVER['REPEATED_PAYMENT_FINALIZE'] = '1';
        $connection = new FakeConnection();
        $connection->withSingleValue(1);

        $this->assertTrue((new PaymentTokenRepository($connection))->isConsumed(self::TOKEN));
    }

    public function testAnUnmarkedTokenIsStillValidWithRepeatedFinalize(): void
    {
        $_SERVER['REPEATED_PAYMENT_FINALIZE'] = '1';
        $connection = new FakeConnection();
        $connection->withSingleValue(0);

        $this->assertFalse((new PaymentTokenRepository($connection))->isConsumed(self::TOKEN));
    }

    public function testAMissingTokenIsConsumedWithRepeatedFinalize(): void
    {
        $_SERVER['REPEATED_PAYMENT_FINALIZE'] = '1';
        $connection = new FakeConnection();

        $this->assertTrue((new PaymentTokenRepository($connection))->isConsumed(self::TOKEN));
    }

    // ------------------------------------------------ PaymentTokenGenerator (6.8)

    public function testATokenOfTheNewGeneratorIsConsumedWhenTheLifecycleNoLongerAcceptsIt(): void
    {
        $_SERVER['V6_8_0_0'] = '1';
        $repository = $this->createRepository(new FakePaymentTokenLifecycle());

        $this->assertTrue($repository->isConsumed(self::TOKEN));
    }

    public function testATokenOfTheNewGeneratorIsValidWhileTheLifecycleAcceptsIt(): void
    {
        $_SERVER['V6_8_0_0'] = '1';
        $repository = $this->createRepository(new FakePaymentTokenLifecycle(['token-id-1']));

        $this->assertFalse($repository->isConsumed(self::TOKEN));
    }

    /**
     * Shopware 6.8 removes JWTFactoryV2, so the service is missing and the flag is not needed.
     */
    public function testTheLifecycleIsAskedWithoutTheTokenFactory(): void
    {
        $connection = new FakeConnection();
        $repository = new PaymentTokenRepository($connection, null, new FakePaymentTokenGenerator(), new FakePaymentTokenLifecycle(['token-id-1']));

        $this->assertFalse($repository->isConsumed(self::TOKEN));
        $this->assertSame([], $connection->getFetchedStatements());
    }

    /**
     * Shopware's finalize rejects a token it cannot read; that path is left to the caller.
     */
    public function testATokenThatCannotBeReadIsReportedAsValid(): void
    {
        $_SERVER['V6_8_0_0'] = '1';
        $repository = new PaymentTokenRepository(new FakeConnection(), new FakeTokenFactory(), new FakePaymentTokenGenerator(decodedTokenId: null), new FakePaymentTokenLifecycle());

        $this->assertFalse($repository->isConsumed(self::TOKEN));
    }

    /**
     * Shopware 6.7.0 up to 6.7.4 with the next major flag: there is no generator yet, so the token
     * came from JWTFactoryV2.
     */
    public function testTheHashIsLookedUpWithTheNextMajorFlagButWithoutTheNewGenerator(): void
    {
        $_SERVER['V6_8_0_0'] = '1';
        $connection = new FakeConnection();
        $connection->withSingleValue(1);
        $repository = new PaymentTokenRepository($connection, new FakeTokenFactory());

        $this->assertFalse($repository->isConsumed(self::TOKEN));
        $this->assertCount(1, $connection->getFetchedStatements());
    }

    private function createRepository(FakePaymentTokenLifecycle $paymentTokenLifecycle): PaymentTokenRepository
    {
        return new PaymentTokenRepository(new FakeConnection(), new FakeTokenFactory(), new FakePaymentTokenGenerator(), $paymentTokenLifecycle);
    }
}
