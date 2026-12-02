<?php

namespace Tests\Feature\Connections;

use Expose\Server\Connections\HttpConnection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Ratchet\ConnectionInterface;

class HttpConnectionTest extends TestCase
{
    /** @var object */
    protected $socket;

    /** @var HttpConnection */
    protected $connection;

    public function setUp(): void
    {
        parent::setUp();

        $this->socket = new class implements ConnectionInterface {
            public $sent = '';
            public $writes = 0;
            public $closed = false;

            public function send($data)
            {
                $this->sent .= $data;
                $this->writes++;

                return $this;
            }

            public function close()
            {
                $this->closed = true;
            }
        };

        $this->connection = new HttpConnection($this->socket);
    }

    #[Test]
    public function it_tells_the_visitor_that_the_connection_closes_after_the_response()
    {
        $this->connection->send("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello");

        $this->assertSame("HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nhello", $this->socket->sent);
    }

    #[Test]
    public function it_replaces_what_the_application_said_about_the_connection()
    {
        $this->connection->send("HTTP/1.1 200 OK\r\nconnection: keep-alive\r\nKeep-Alive: timeout=5\r\nContent-Length: 0\r\n\r\n");

        $this->assertSame("HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n", $this->socket->sent);
    }

    #[Test]
    public function it_waits_for_the_whole_head_when_it_arrives_in_pieces()
    {
        $this->connection->send('HT');
        $this->connection->send("TP/1.1 200 OK\r\nContent-");
        $this->assertSame('', $this->socket->sent);

        $this->connection->send("Length: 5\r\n\r\nhel");
        $this->connection->send('lo');

        $this->assertSame("HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nhello", $this->socket->sent);
    }

    #[Test]
    public function it_only_touches_the_head_of_the_response()
    {
        $body = "HTTP/1.1 200 OK\r\nConnection: keep-alive\r\n\r\n";

        $this->connection->send("HTTP/1.1 200 OK\r\nContent-Length: ".strlen($body)."\r\n\r\n");
        $this->connection->send($body);

        $this->assertStringEndsWith("Connection: close\r\n\r\n".$body, $this->socket->sent);
    }

    #[Test]
    public function it_leaves_responses_that_switch_protocols_alone()
    {
        $response = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n\r\n";

        $this->connection->send($response);
        $this->connection->send("HTTP/1.1 200 OK\r\n\r\n");

        $this->assertSame($response."HTTP/1.1 200 OK\r\n\r\n", $this->socket->sent);
    }

    #[Test]
    public function it_leaves_a_response_alone_that_asks_for_an_upgrade_without_the_status()
    {
        $response = "HTTP/1.1 426 Upgrade Required\r\nConnection: Upgrade\r\nUpgrade: TLS/1.3\r\n\r\n";

        $this->connection->send($response);

        $this->assertSame($response, $this->socket->sent);
    }

    #[Test]
    public function it_passes_interim_responses_and_marks_the_one_that_follows()
    {
        $this->connection->send("HTTP/1.1 103 Early Hints\r\nLink: </app.css>; rel=preload\r\n\r\n");

        $this->assertSame("HTTP/1.1 103 Early Hints\r\nLink: </app.css>; rel=preload\r\n\r\n", $this->socket->sent);

        $this->connection->send("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");

        $this->assertStringEndsWith("HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n", $this->socket->sent);
    }

    #[Test]
    public function it_passes_on_what_is_not_a_http_response()
    {
        $this->connection->send('garbage');
        $this->connection->send("\r\n\r\nmore");

        $this->assertSame("garbage\r\n\r\nmore", $this->socket->sent);
    }

    #[Test]
    public function it_stops_waiting_for_a_head_that_gets_too_large()
    {
        $response = "HTTP/1.1 200 OK\r\nX-Filler: ".str_repeat('a', 70000);

        $this->connection->send($response);

        $this->assertSame($response, $this->socket->sent);
    }

    #[Test]
    public function it_sends_an_unfinished_head_when_the_connection_closes()
    {
        $this->connection->send("HTTP/1.1 200 OK\r\nContent-Le");
        $this->assertSame('', $this->socket->sent);

        $this->connection->close();

        $this->assertSame("HTTP/1.1 200 OK\r\nContent-Le", $this->socket->sent);
        $this->assertTrue($this->socket->closed);
    }

    #[Test]
    public function it_emits_what_it_sends()
    {
        $emitted = '';
        $this->connection->on('data', function ($data) use (&$emitted) {
            $emitted .= $data;
        });

        $this->connection->send('HTTP/1.1 200 OK');
        $this->connection->send("\r\n\r\nbody");

        $this->assertSame($this->socket->sent, $emitted);
        $this->assertSame(1, $this->socket->writes);
    }

    #[Test]
    public function it_accepts_messages_that_are_not_strings()
    {
        $this->connection->send(new class {
            public function __toString()
            {
                return "HTTP/1.0 204 No Content\r\n\r\n";
            }
        });

        $this->assertSame("HTTP/1.0 204 No Content\r\nConnection: close\r\n\r\n", $this->socket->sent);
    }
}
