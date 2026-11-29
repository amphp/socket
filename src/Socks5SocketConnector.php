<?php declare(strict_types=1);

namespace Amp\Socket;

use Amp\ByteStream\StreamException;
use Amp\Cancellation;
use Amp\ForbidCloning;
use Amp\ForbidSerialization;
use League\Uri\Uri;

/** @api */
final class Socks5SocketConnector implements SocketConnector
{
    private const REPLIES = [
        0 => 'succeeded',
        1 => 'general SOCKS server failure',
        2 => 'connection not allowed by ruleset',
        3 => 'Network unreachable',
        4 => 'Host unreachable',
        5 => 'Connection refused',
        6 => 'TTL expired',
        7 => 'Command not supported',
        8 => 'Address type not supported'
    ];

    /**
     * @throws SocketException
     * @see https://datatracker.ietf.org/doc/html/rfc1928#section-3
     */
    private static function writeHello(?string $username, ?string $password, Socket $socket): void
    {
        $methods = \chr(0);
        if (isset($username) && isset($password)) {
            $methods .= \chr(2);
        }

        try {
            $socket->write(\chr(5) . \chr(\strlen($methods)) . $methods);
        } catch (StreamException $exception) {
            throw new SocketException('Failed to write hello: ' . $exception->getMessage(), previous: $exception);
        }
    }

    /**
     * @throws SocketException
     * @see https://datatracker.ietf.org/doc/html/rfc1928#section-4
     */
    private static function writeConnectRequest(Uri $uri, Socket $socket): void
    {
        $host = $uri->getHost();
        if ($host === null) {
            throw new SocketException("Host is null!");
        }

        $port = $uri->getPort();
        if ($port === null) {
            throw new SocketException("Port is null!");
        }

        $payload = \pack('C3', 0x5, 0x1, 0x0);

        // League returns IPv6 hosts in the bracketed IP-literal form (e.g. "[::1]"); strip the brackets so the
        // address is recognized and encoded as an IPv6 literal rather than a domain name.
        $ip = \inet_pton(\str_starts_with($host, '[') ? \substr($host, 1, -1) : $host);
        if ($ip !== false) {
            $payload .= \chr(\strlen($ip) === 4 ? 0x1 : 0x4) . $ip;
        } else {
            if (\strlen($host) > 255) {
                throw new SocketException("Host exceeds maximum length of 255 bytes: $host");
            }

            $payload .= \chr(0x3) . \chr(\strlen($host)) . $host;
        }

        $payload .= \pack('n', $port);

        try {
            $socket->write($payload);
        } catch (StreamException $exception) {
            throw new SocketException(
                'Failed to write connect request: ' . $exception->getMessage(),
                previous: $exception,
            );
        }
    }

    use ForbidCloning;
    use ForbidSerialization;

    /**
     * @throws SocketException
     */
    public static function tunnel(
        Socket $socket,
        string $target,
        ?string $username,
        ?string $password,
        ?Cancellation $cancellation,
    ): void {
        if (($username === null) !== ($password === null)) {
            throw new \Error("Both or neither username and password must be provided!");
        }

        $scheme = \strstr($target, '://', true);
        $target = match ($scheme) {
            'tcp' => $target,
            false => 'tcp://' . $target,
            default => throw new \ValueError('Only tcp allowed for target scheme; got ' . $scheme),
        };

        try {
            $uri = Uri::new($target);
        } catch (\Exception $exception) {
            throw new SocketException('Invalid SOCKS5 target: ' . $target, previous: $exception);
        }

        $read = function (int $length) use ($socket, $cancellation): string {
            \assert($length > 0);

            $buffer = '';

            do {
                $limit = $length - \strlen($buffer);
                \assert($limit > 0);

                $chunk = $socket->read($cancellation, $limit);
                if ($chunk === null) {
                    throw new SocketException("The socket was closed before the tunnel could be established");
                }

                $buffer .= $chunk;
            } while (\strlen($buffer) !== $length);

            return $buffer;
        };

        self::writeHello($username, $password, $socket);

        $version = \ord($read(1));
        if ($version !== 5) {
            throw new SocketException("Wrong SOCKS5 version: $version");
        }

        $method = \ord($read(1));
        if ($method === 2) {
            if ($username === null || $password === null) {
                throw new SocketException("Unexpected method: $method");
            }

            try {
                $socket->write(
                    \chr(1) .
                    \chr(\strlen($username)) .
                    $username .
                    \chr(\strlen($password)) .
                    $password
                );
            } catch (StreamException $exception) {
                throw new SocketException('Failed to write data: ' . $exception->getMessage(), previous: $exception);
            }

            $version = \ord($read(1));
            if ($version !== 1) {
                throw new SocketException("Wrong authorized SOCKS version: $version");
            }

            $result = \ord($read(1));
            if ($result !== 0) {
                throw new SocketException("Wrong authorization status: $result");
            }
        } elseif ($method !== 0) {
            throw new SocketException("Unexpected method: $method");
        }

        self::writeConnectRequest($uri, $socket);

        $version = \ord($read(1));
        if ($version !== 5) {
            throw new SocketException("Wrong SOCKS5 version: $version");
        }

        $reply = \ord($read(1));
        if ($reply !== 0) {
            /** @psalm-suppress InvalidArrayOffset */
            $reply = self::REPLIES[$reply] ?? $reply;
            throw new SocketException("Wrong SOCKS5 reply: $reply");
        }

        $rsv = \ord($read(1));
        if ($rsv !== 0) {
            throw new SocketException("Wrong SOCKS5 RSV: $rsv");
        }

        $addressType = \ord($read(1));
        $read(match ($addressType) {
            0x1 => 6,
            0x4 => 18,
            0x3 => \ord($read(1)) + 2,
            default => throw new SocketException("Unsupported SOCKS5 address type: $addressType"),
        });
    }

    public function __construct(
        private readonly SocketAddress|string $proxyAddress,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        private readonly ?SocketConnector $socketConnector = null,
    ) {
        if (($username === null) !== ($password === null)) {
            throw new \Error("Both or neither username and password must be provided!");
        }
    }

    #[\Override]
    public function connect(SocketAddress|string $uri, ?ConnectContext $context = null, ?Cancellation $cancellation = null): Socket
    {
        $connector = $this->socketConnector ?? socketConnector();

        $socket = $connector->connect($this->proxyAddress, $context, $cancellation);

        try {
            self::tunnel($socket, (string) $uri, $this->username, $this->password, $cancellation);
        } catch (SocketException $exception) {
            throw new ConnectException('SOCKS5 connection failed: ' . $exception->getMessage(), previous: $exception);
        }

        return $socket;
    }
}
