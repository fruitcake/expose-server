<?php

namespace Tests\Feature\Yamux;

use Expose\Server\Yamux\Session;
use Expose\Server\Yamux\Stream;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SessionTest extends TestCase
{
    /** @var Session */
    protected $client;

    /** @var Session */
    protected $server;

    /** Frames written by each side, in the order they were sent. */
    protected $sent = ['client' => [], 'server' => []];

    protected $closedTransports = [];

    /** When false, what the server writes is held back instead of delivered. */
    protected $deliverToClient = true;

    protected $heldBack = '';

    public function setUp(): void
    {
        parent::setUp();

        $this->client = new Session(function (string $data) {
            $this->sent['client'][] = $data;
            $this->server->feed($data);
        }, function () {
            $this->closedTransports[] = 'client';
        }, true);

        $this->server = new Session(function (string $data) {
            $this->sent['server'][] = $data;

            if ($this->deliverToClient) {
                $this->client->feed($data);
            } else {
                $this->heldBack .= $data;
            }
        }, function () {
            $this->closedTransports[] = 'server';
        });
    }

    #[Test]
    public function it_opens_streams_with_odd_ids_for_clients_and_even_ids_for_servers()
    {
        $accepted = [];
        $this->server->on('stream', function (Stream $stream) use (&$accepted) {
            $accepted[] = $stream->id();
        });
        $this->client->on('stream', function (Stream $stream) use (&$accepted) {
            $accepted[] = $stream->id();
        });

        $this->assertSame(1, $this->client->open()->id());
        $this->assertSame(3, $this->client->open()->id());
        $this->assertSame(2, $this->server->open()->id());

        $this->assertSame([1, 3, 2], $accepted);
        $this->assertSame(hex2bin('000100010000000100000000'), $this->sent['client'][0]);
        $this->assertSame(hex2bin('000100020000000100000000'), $this->sent['server'][0]);
    }

    #[Test]
    public function it_passes_data_in_both_directions()
    {
        $received = [];

        $this->server->on('stream', function (Stream $stream) use (&$received) {
            $stream->on('data', function ($data) use (&$received, $stream) {
                $received[] = 'server:'.$data;
                $stream->write('pong');
            });
        });

        $stream = $this->client->open();
        $stream->on('data', function ($data) use (&$received) {
            $received[] = 'client:'.$data;
        });
        $stream->write('ping');

        $this->assertSame(['server:ping', 'client:pong'], $received);
    }

    #[Test]
    public function it_reassembles_frames_that_arrive_in_pieces()
    {
        $received = '';
        $server = new Session(function () {
        }, function () {
        });
        $server->on('stream', function (Stream $stream) use (&$received) {
            $stream->on('data', function ($data) use (&$received) {
                $received .= $data;
            });
        });

        $bytes = hex2bin('000100010000000100000000').hex2bin('000000000000000100000005').'hello';

        foreach (str_split($bytes, 3) as $piece) {
            $server->feed($piece);
        }

        $this->assertSame('hello', $received);
    }

    #[Test]
    public function it_transfers_more_than_a_window_when_the_receiver_keeps_reading()
    {
        $payload = random_bytes(Session::INITIAL_WINDOW * 4 + 123);
        $received = '';

        $this->server->on('stream', function (Stream $stream) use (&$received) {
            $stream->on('data', function ($data) use (&$received) {
                $received .= $data;
            });
        });

        $this->client->open()->write($payload);

        $this->assertSame(strlen($payload), strlen($received));
        $this->assertTrue($payload === $received);
    }

    #[Test]
    public function it_does_not_send_more_than_the_window_allows()
    {
        $this->deliverToClient = false;

        $received = 0;
        $this->server->on('stream', function (Stream $stream) use (&$received) {
            $stream->on('data', function ($data) use (&$received) {
                $received += strlen($data);
            });
        });

        // The window updates of the server are held back, so the client has
        // to stop after one window.
        $stream = $this->client->open();
        $stream->write(str_repeat('a', Session::INITIAL_WINDOW * 2));

        $this->assertSame(Session::INITIAL_WINDOW, $received);

        $this->client->feed($this->heldBack);

        $this->assertSame(Session::INITIAL_WINDOW * 2, $received);
    }

    #[Test]
    public function it_closes_a_stream_once_both_sides_finished()
    {
        $events = [];

        $this->server->on('stream', function (Stream $stream) use (&$events) {
            $stream->on('data', function ($data) use (&$events) {
                $events[] = 'server data '.$data;
            });
            $stream->on('end', function () use (&$events, $stream) {
                $events[] = 'server end';
                $stream->end('bye');
            });
            $stream->on('close', function () use (&$events) {
                $events[] = 'server close';
            });
        });

        $stream = $this->client->open();
        $stream->on('data', function ($data) use (&$events) {
            $events[] = 'client data '.$data;
        });
        $stream->on('end', function () use (&$events) {
            $events[] = 'client end';
        });
        $stream->on('close', function () use (&$events) {
            $events[] = 'client close';
        });

        $stream->end('hi');

        $this->assertSame([
            'server data hi',
            'server end',
            'client data bye',
            'client end',
            'client close',
            'server close',
        ], $events);
        $this->assertSame(0, $this->client->streamCount());
        $this->assertSame(0, $this->server->streamCount());
    }

    #[Test]
    public function it_resets_a_stream_that_is_closed_before_it_finished()
    {
        $closed = false;

        $this->server->on('stream', function (Stream $stream) use (&$closed) {
            $stream->on('close', function () use (&$closed) {
                $closed = true;
            });
        });

        $stream = $this->client->open();
        $stream->close();

        $this->assertTrue($closed);
        $this->assertTrue($stream->isClosed());
        $this->assertSame(hex2bin('000100080000000100000000'), end($this->sent['client']));
        $this->assertSame(0, $this->server->streamCount());
    }

    #[Test]
    public function it_ignores_frames_for_streams_it_already_closed()
    {
        $stream = $this->server->open();
        $stream->close();

        $this->client->feed('');
        $this->server->feed(hex2bin('000000000000000200000003').'abc');

        $this->assertFalse($this->server->isClosed());
    }

    #[Test]
    public function it_accepts_a_stream_that_is_opened_with_a_data_frame()
    {
        $received = '';
        $this->server->on('stream', function (Stream $stream) use (&$received) {
            $stream->on('data', function ($data) use (&$received) {
                $received .= $data;
            });
        });

        $this->server->feed(hex2bin('000000010000000100000002').'hi');

        $this->assertSame('hi', $received);
        $this->assertSame(hex2bin('000100020000000100000000'), end($this->sent['server']));
    }

    #[Test]
    public function it_delivers_the_data_of_a_frame_before_ending_the_stream()
    {
        $events = [];
        $this->server->on('stream', function (Stream $stream) use (&$events) {
            $stream->on('data', function ($data) use (&$events) {
                $events[] = $data;
            });
            $stream->on('end', function () use (&$events) {
                $events[] = 'end';
            });
        });

        $this->server->feed(hex2bin('000100010000000100000000'));
        $this->server->feed(hex2bin('000000040000000100000004').'last');

        $this->assertSame(['last', 'end'], $events);
    }

    #[Test]
    public function it_does_not_answer_a_reset_with_a_reset()
    {
        $closed = false;
        $stream = $this->server->open();
        $stream->on('close', function () use (&$closed) {
            $closed = true;
        });
        $frames = count($this->sent['server']);

        $this->server->feed(hex2bin('000100080000000200000000'));

        $this->assertTrue($closed);
        $this->assertCount($frames, $this->sent['server']);
        $this->assertSame(0, $this->server->streamCount());
    }

    #[Test]
    public function it_ignores_writes_after_the_stream_was_ended_or_closed()
    {
        $received = '';
        $this->server->on('stream', function (Stream $stream) use (&$received) {
            $stream->on('data', function ($data) use (&$received) {
                $received .= $data;
            });
        });

        $stream = $this->client->open();
        $stream->end('one');
        $stream->write('two');
        $stream->end('three');

        $this->assertSame('one', $received);
        $this->assertFalse($stream->isWritable());

        $stream->close();
        $stream->write('four');
        $stream->close();

        $this->assertSame('one', $received);
    }

    #[Test]
    public function it_sends_what_was_queued_before_it_ends_the_stream()
    {
        $this->deliverToClient = false;

        $received = 0;
        $ended = false;
        $this->server->on('stream', function (Stream $stream) use (&$received, &$ended) {
            $stream->on('data', function ($data) use (&$received) {
                $received += strlen($data);
            });
            $stream->on('end', function () use (&$ended) {
                $ended = true;
            });
        });

        $stream = $this->client->open();
        $stream->end(str_repeat('a', Session::INITIAL_WINDOW + 10));

        $this->assertSame(Session::INITIAL_WINDOW, $received);
        $this->assertFalse($ended);

        $this->client->feed($this->heldBack);

        $this->assertSame(Session::INITIAL_WINDOW + 10, $received);
        $this->assertTrue($ended);
    }

    #[Test]
    public function it_closes_when_the_other_side_goes_away()
    {
        $this->server->feed(hex2bin('000300000000000000000000'));

        $this->assertTrue($this->server->isClosed());
    }

    #[Test]
    public function it_closes_on_a_frame_that_is_larger_than_a_window()
    {
        $this->server->feed(hex2bin('000100010000000100000000'));
        $this->server->feed(pack('CCnNN', 0, 0, 0, 1, 16 * 1024 * 1024));

        $this->assertTrue($this->server->isClosed());
    }

    #[Test]
    public function it_answers_pings()
    {
        $this->server->feed(hex2bin('000200010000000000000007'));

        $this->assertSame(hex2bin('000200020000000000000007'), end($this->sent['server']));
    }

    #[Test]
    public function it_closes_when_a_keep_alive_ping_is_not_answered()
    {
        $this->deliverToClient = false;

        $this->server->keepAlive();
        $this->assertFalse($this->server->isClosed());

        $this->server->keepAlive();
        $this->assertTrue($this->server->isClosed());
        $this->assertContains('server', $this->closedTransports);
    }

    #[Test]
    public function it_stays_open_when_keep_alive_pings_are_answered()
    {
        $this->server->keepAlive();
        $this->server->keepAlive();
        $this->server->keepAlive();

        $this->assertFalse($this->server->isClosed());
    }

    #[Test]
    public function it_closes_on_bytes_that_are_not_yamux()
    {
        $closed = false;
        $this->server->on('close', function () use (&$closed) {
            $closed = true;
        });

        $this->server->feed("GET / HTTP/1.1\r\n\r\n");

        $this->assertTrue($closed);
        $this->assertTrue($this->server->isClosed());
    }

    #[Test]
    public function it_closes_when_the_other_side_opens_a_stream_with_an_id_that_is_not_theirs()
    {
        $this->server->feed(hex2bin('000100010000000200000000'));

        $this->assertTrue($this->server->isClosed());
    }

    #[Test]
    public function it_closes_when_more_data_arrives_than_the_window_allows()
    {
        $this->server->feed(hex2bin('000100010000000100000000'));

        $frame = pack('CCnNN', 0, 0, 0, 1, Session::INITIAL_WINDOW).str_repeat('a', Session::INITIAL_WINDOW);
        $this->server->on('stream', function () {
        });

        // Nobody listens for data on the stream, but it is handed on and the
        // window given back all the same: two full windows are fine.
        $this->server->feed($frame);
        $this->server->feed($frame);
        $this->assertFalse($this->server->isClosed());

        // A single frame above the window is not.
        $this->server->feed(pack('CCnNN', 0, 0, 0, 1, Session::INITIAL_WINDOW + 1));
        $this->assertTrue($this->server->isClosed());
    }

    #[Test]
    public function it_closes_its_streams_together_with_the_session()
    {
        $closed = 0;
        $stream = $this->server->open();
        $stream->on('close', function () use (&$closed) {
            $closed++;
        });

        $this->server->close();
        $this->server->close();

        $this->assertSame(1, $closed);
        $this->assertSame(['server'], $this->closedTransports);

        $this->expectException(\RuntimeException::class);
        $this->server->open();
    }
}
