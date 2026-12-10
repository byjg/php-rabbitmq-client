<?php

namespace Tests;

use ByJG\MessageQueueClient\Connector\Pipe;
use ByJG\MessageQueueClient\Envelope;
use ByJG\MessageQueueClient\Message;
use ByJG\MessageQueueClient\RabbitMQ\RabbitMQConnector;
use ByJG\Util\Uri;
use Closure;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Message\AMQPMessage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Replaces the broker with a fake channel that delivers one message, so the consume() loop can be
 * exercised without RabbitMQ. Any reconnection after the first one fails, which together with
 * max_attempts=0 makes consume() throw instead of looping forever when it does not stop.
 */
class FakeChannelRabbitMQConnector extends RabbitMQConnector
{
    public int $connections = 0;

    public function __construct(private readonly TestCase $test)
    {
    }

    #[\Override]
    protected function lazyConnect(Pipe $pipe): array
    {
        if (++$this->connections > 1) {
            throw new RuntimeException('consume() reconnected after the handler returned Message::EXIT');
        }

        $consuming = false;
        $callback = null;

        $channel = (fn() => $this->createStub(AMQPChannel::class))->call($this->test);
        $channel->method('basic_consume')->willReturnCallback(
            function ($queue, $tag, $noLocal, $noAck, $exclusive, $nowait, $closure) use (&$consuming, &$callback) {
                $consuming = true;
                $callback = $closure;
                return $tag;
            }
        );
        $channel->method('is_consuming')->willReturnCallback(function () use (&$consuming) {
            return $consuming;
        });
        $channel->method('basic_cancel')->willReturnCallback(function () use (&$consuming) {
            $consuming = false;
            return null;
        });
        $channel->method('wait')->willReturnCallback(function () use (&$callback, $channel) {
            $message = new AMQPMessage('body');
            $message->setChannel($channel);
            $message->setDeliveryInfo(1, false, 'exchange', 'routing');
            $message->setConsumerTag('consumer');
            /** @var Closure $callback */
            $callback($message);
            return null;
        });

        $driver = (fn() => $this->createStub(AbstractConnection::class))->call($this->test);

        return [$driver, $channel];
    }
}

class ConsumeExitTest extends TestCase
{
    private function connector(): FakeChannelRabbitMQConnector
    {
        $connector = new FakeChannelRabbitMQConnector($this);
        // No single_run: Message::EXIT alone must end consume().
        $connector->setUp(new Uri("amqp://guest:guest@localhost:5672?max_attempts=0"));
        return $connector;
    }

    public function testExitFromTheHandlerEndsConsumeWithoutSingleRun(): void
    {
        $connector = $this->connector();
        $received = 0;

        $connector->consume(
            new Pipe('exit_test'),
            function (Envelope $envelope) use (&$received) {
                $received++;
                return Message::ACK | Message::EXIT;
            },
            fn(Envelope $envelope, \Throwable $ex) => throw $ex
        );

        $this->assertSame(1, $received);
        $this->assertSame(1, $connector->connections);
    }

    public function testExitFromTheErrorHandlerEndsConsumeWithoutSingleRun(): void
    {
        $connector = $this->connector();
        $errors = 0;

        $connector->consume(
            new Pipe('exit_test'),
            fn(Envelope $envelope) => throw new RuntimeException('handler failed'),
            function (Envelope $envelope, \Throwable $ex) use (&$errors) {
                $errors++;
                return Message::NACK | Message::EXIT;
            }
        );

        $this->assertSame(1, $errors);
        $this->assertSame(1, $connector->connections);
    }
}
