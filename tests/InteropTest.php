<?php
use Charm\Interop\DefaultFactories;
use Charm\Interop\InjectedLogger;
use Charm\Interop\InjectedResponseFactory;
use Charm\Interop\InjectedStreamFactory;
use Charm\Interop\NotConfiguredException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

class InteropConsumerA {
    use InjectedLogger;
    use InjectedResponseFactory;
    use InjectedStreamFactory;

    public function getLogger(): LoggerInterface {
        return $this->logger();
    }

    public function getResponseFactory(): ResponseFactoryInterface {
        return $this->responseFactory();
    }
}

class InteropConsumerB {
    use InjectedResponseFactory;
}

final class InteropTest extends TestCase {

    protected function tearDown(): void {
        foreach ([InteropConsumerA::class, InteropConsumerB::class] as $class) {
            foreach (['Psr_Log_LoggerInterface', 'Psr_Http_Message_ResponseFactoryInterface', 'Psr_Http_Message_StreamFactoryInterface'] as $prop) {
                if (property_exists($class, $prop)) {
                    $class::$$prop = null;
                }
            }
        }
        DefaultFactories::$Psr_Log_LoggerInterface = null;
        DefaultFactories::$Psr_Http_Message_ResponseFactoryInterface = null;
        DefaultFactories::$Psr_Http_Message_StreamFactoryInterface = null;
    }

    public function testResponseFactoryThrowsWhenNotConfigured(): void {
        $this->expectException(NotConfiguredException::class);
        $this->expectExceptionCode(500);
        $this->expectExceptionMessage(InteropConsumerA::class . '::$Psr_Http_Message_ResponseFactoryInterface');
        (new InteropConsumerA())->getResponseFactory();
    }

    public function testStreamFactoryThrowsWhenNotConfigured(): void {
        $this->expectException(NotConfiguredException::class);
        $this->expectExceptionMessage(StreamFactoryInterface::class);
        (new InteropConsumerA())->streamFactory();
    }

    public function testConsumerFactoryReceivesInstance(): void {
        $factory = $this->createStub(ResponseFactoryInterface::class);
        $received = null;
        InteropConsumerA::$Psr_Http_Message_ResponseFactoryInterface = function ($who) use ($factory, &$received) {
            $received = $who;
            return $factory;
        };

        $consumer = new InteropConsumerA();
        $this->assertSame($factory, $consumer->getResponseFactory());
        $this->assertSame($consumer, $received);
    }

    public function testDefaultFactoryIsUsedAsFallback(): void {
        $factory = $this->createStub(StreamFactoryInterface::class);
        DefaultFactories::$Psr_Http_Message_StreamFactoryInterface = fn() => $factory;

        $this->assertSame($factory, (new InteropConsumerA())->streamFactory());
    }

    public function testConsumerFactoryTakesPrecedenceOverDefault(): void {
        $default = $this->createStub(StreamFactoryInterface::class);
        $specific = $this->createStub(StreamFactoryInterface::class);
        DefaultFactories::$Psr_Http_Message_StreamFactoryInterface = fn() => $default;
        InteropConsumerA::$Psr_Http_Message_StreamFactoryInterface = fn() => $specific;

        $this->assertSame($specific, (new InteropConsumerA())->streamFactory());
    }

    public function testConfigurationIsPerConsumerClass(): void {
        InteropConsumerA::$Psr_Http_Message_ResponseFactoryInterface = fn() => $this->createStub(ResponseFactoryInterface::class);

        $this->expectException(NotConfiguredException::class);
        (new class extends InteropConsumerB {
            public function get() { return $this->responseFactory(); }
        })->get();
    }

    public function testConfiguredLoggerIsReturned(): void {
        $logger = $this->createStub(LoggerInterface::class);
        DefaultFactories::$Psr_Log_LoggerInterface = fn() => $logger;

        $this->assertSame($logger, (new InteropConsumerA())->getLogger());
    }

    public function testDefaultLoggerWritesInterpolatedMessageToStderr(): void {
        $script = 'require ' . var_export(__DIR__ . '/../vendor/autoload.php', true) . ';'
            . 'class C { use Charm\Interop\InjectedLogger; function go() { $this->logger()->warning("Hello {name} {skip}", ["name" => "World", "skip" => [1]]); } }'
            . '(new C)->go();';
        $proc = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($proc), $stderr);

        $this->assertSame('', $stdout);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d \[C\] \[warning\] Hello World \{skip\}$/', trim($stderr));
    }

    #[DataProvider('exceptionProvider')]
    public function testNotConfiguredExceptionMessage(string $class, string $prop, string $interface): void {
        $e = new NotConfiguredException($class, $prop, $interface);
        $this->assertSame("$class::$prop has not been configured with a factory that provides instances of $interface", $e->getMessage());
        $this->assertSame(500, $e->getCode());
    }

    public static function exceptionProvider(): array {
        return [
            'response' => ['Foo', '$Psr_Http_Message_ResponseFactoryInterface', ResponseFactoryInterface::class],
            'stream' => ['Bar\\Baz', '$Psr_Http_Message_StreamFactoryInterface', StreamFactoryInterface::class],
        ];
    }
}
