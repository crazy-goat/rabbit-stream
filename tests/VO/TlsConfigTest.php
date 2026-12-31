<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\VO;

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\TlsConfig;
use PHPUnit\Framework\TestCase;
use Throwable;

class TlsConfigTest extends TestCase
{
    public function testDefaultsEnablePeerAndHostnameVerification(): void
    {
        $config = new TlsConfig();
        $context = $config->toStreamContext();

        self::assertTrue($context['ssl']['verify_peer']);
        self::assertTrue($context['ssl']['verify_peer_name']);
    }

    public function testEmptyConfigProducesMinimalContext(): void
    {
        $config = new TlsConfig();

        self::assertSame(
            ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]],
            $config->toStreamContext()
        );
    }

    public function testFullConfigMapsAllOptions(): void
    {
        $config = new TlsConfig(
            cafile: '/etc/ssl/ca.pem',
            localCert: '/etc/ssl/client.crt',
            localPk: '/etc/ssl/client.key',
            passphrase: 'secret',
            peerName: 'rabbit.internal',
            verifyPeer: false,
            verifyPeerName: false,
        );

        self::assertSame([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'cafile' => '/etc/ssl/ca.pem',
                'local_cert' => '/etc/ssl/client.crt',
                'local_pk' => '/etc/ssl/client.key',
                'passphrase' => 'secret',
                'peer_name' => 'rabbit.internal',
            ],
        ], $config->toStreamContext());
    }

    public function testVerificationCanBeDisabledExplicitly(): void
    {
        $context = (new TlsConfig(verifyPeer: false, verifyPeerName: false))->toStreamContext();

        self::assertFalse($context['ssl']['verify_peer']);
        self::assertFalse($context['ssl']['verify_peer_name']);
    }

    public function testWithPeerNameReturnsACopyThatKeepsEveryOtherField(): void
    {
        $config = new TlsConfig(
            cafile: '/ca.pem',
            localCert: '/client.pem',
            localPk: '/client-key.pem',
            passphrase: 'secret',
            verifyPeer: false,
            verifyPeerName: false,
        );

        $changed = $config->withPeerName('broker.example');

        self::assertNotSame($config, $changed);
        self::assertNull($config->peerName, 'the original config is immutable');
        self::assertSame('broker.example', $changed->peerName);
        self::assertSame('/ca.pem', $changed->cafile);
        self::assertSame('/client.pem', $changed->localCert);
        self::assertSame('/client-key.pem', $changed->localPk);
        self::assertSame('secret', $changed->getPassphrase());
        self::assertFalse($changed->verifyPeer);
        self::assertFalse($changed->verifyPeerName);
    }

    public function testWithPeerNameReturnsTheSameInstanceWhenTheNameMatches(): void
    {
        $config = new TlsConfig(peerName: 'broker.example');

        self::assertSame($config, $config->withPeerName('broker.example'));
        self::assertNull($config->withPeerName(null)->peerName, 'null clears the peer name');
    }

    public function testJsonEncodeOmitsPassphrase(): void
    {
        $json = (string) json_encode(new TlsConfig(localPk: '/k.pem', passphrase: 'example-passphrase'));

        self::assertStringNotContainsString('example-passphrase', $json);
        self::assertStringContainsString('/k.pem', $json);
    }

    public function testSerializeOmitsPassphraseAndKeepsOtherFields(): void
    {
        $config = new TlsConfig(cafile: '/ca.pem', passphrase: 'example-passphrase', verifyPeer: false);
        $serialized = serialize($config);

        self::assertStringNotContainsString('example-passphrase', $serialized);

        $restored = unserialize($serialized);
        self::assertInstanceOf(TlsConfig::class, $restored);
        self::assertSame('/ca.pem', $restored->cafile);
        self::assertFalse($restored->verifyPeer);
        self::assertTrue($restored->verifyPeerName);
        self::assertNull($restored->getPassphrase());
    }

    public function testConnectionStillReadsPassphrase(): void
    {
        $context = (new TlsConfig(passphrase: 'example-passphrase'))->toStreamContext();

        self::assertSame('example-passphrase', $context['ssl']['passphrase']);
    }

    public function testStackTraceOfConnectionCreateHoldsNoPassphrase(): void
    {
        $trace = $this->traceOf(static function (): void {
            Connection::create(
                requestedFrameMax: -1,
                tls: new TlsConfig(passphrase: 'example-passphrase'),
            );
        });

        self::assertStringNotContainsString('example-passphrase', $trace);
    }

    public function testStackTraceOfStreamConnectionHoldsNoPassphrase(): void
    {
        $trace = $this->traceOf(static function (): void {
            new StreamConnection(socketTimeout: 0.0, tls: new TlsConfig(passphrase: 'example-passphrase'));
        });

        self::assertStringNotContainsString('example-passphrase', $trace);
    }

    public function testVarExportArrayCastAndPrintRDoNotShowPassphrase(): void
    {
        $config = new TlsConfig(localPk: '/k.pem', passphrase: 'example-passphrase');

        self::assertStringNotContainsString('example-passphrase', var_export($config, true));
        self::assertStringNotContainsString('example-passphrase', print_r((array) $config, true));
        self::assertStringNotContainsString('example-passphrase', print_r($config, true));
        self::assertStringContainsString('/k.pem', var_export($config, true));
        self::assertSame('example-passphrase', $config->getPassphrase());
        self::assertNull((new TlsConfig())->getPassphrase());
    }

    public function testStackTraceOfObjectHoldingTlsConfigHoldsNoPassphrase(): void
    {
        $trace = $this->traceOf(static function (): void {
            $stream = new StreamConnection('127.0.0.1', 5551, tls: new TlsConfig(passphrase: 'example-passphrase'));
            Connection::create(requestedFrameMax: -1, streamConnection: $stream);
        });

        self::assertStringNotContainsString('example-passphrase', $trace);
    }

    public function testTraceControlShowsHarmlessArguments(): void
    {
        $trace = $this->traceOf(static function (): void {
            new StreamConnection('control-host.invalid', 5551, socketTimeout: 0.0);
        });

        self::assertStringContainsString('control-host.invalid', $trace);
    }

    private function traceOf(callable $call): string
    {
        if (PHP_VERSION_ID < 80200) {
            self::markTestSkipped('#[\\SensitiveParameter] needs PHP 8.2');
        }
        $old = ini_set('zend.exception_ignore_args', '0');

        try {
            $call();
        } catch (Throwable $e) {
            return var_export($e->getTrace(), true) . json_encode($e->getTrace());
        } finally {
            ini_set('zend.exception_ignore_args', (string) $old);
        }
        self::fail('Expected an exception');
    }
}
