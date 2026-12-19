<?php

namespace Wexample\SymfonyRemoteVies\Service;

use DateTimeImmutable;
use RuntimeException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Class\RemoteStatus;
use Wexample\SymfonyRemote\Class\AbstractHttpRemote;
use Wexample\SymfonyRemoteVies\Class\ViesCheck;
use Wexample\SymfonyRemoteVies\Exception\ViesException;

/**
 * Checks an EU VAT number against VIES, the European Commission's register, which
 * forwards each question to the member state's own. A business buyer from another
 * member state is only invoiced without VAT when VIES says its number is valid.
 *
 * A verdict, valid or not, is cached for a day: a checkout asks the same question
 * at every price it computes.
 */
class ViesClient extends AbstractHttpRemote
{
    public const string KEY = 'vies';

    public const string DEFAULT_URL = 'https://ec.europa.eu/taxation_customs/vies/rest-api';

    private const int CACHE_TTL = 24 * 3600;

    /** The ISO codes VIES spells otherwise. */
    private const array PREFIXES = ['GR' => 'EL'];

    /** What VIES answers when the question itself is not a VAT number: a verdict, not a failure. */
    private const string ERROR_INVALID_INPUT = 'INVALID_INPUT';

    public function __construct(
        HttpClientInterface $httpClient,
        private readonly string $url = self::DEFAULT_URL,
        private readonly ?string $requester = null,
        private readonly ?CacheInterface $cache = null,
        ClientOptions $options = new ClientOptions(),
    ) {
        parent::__construct($httpClient, $options);
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getLabel(): string
    {
        return 'VIES VAT number check';
    }

    protected function probe(): RemoteStatus
    {
        return $this->request('GET', $this->endpoint('/check-status'), [], static function (ResponseInterface $response): RemoteStatus {
            if (200 !== $response->getStatusCode()) {
                return RemoteStatus::down('HTTP '.$response->getStatusCode());
            }

            return ($response->toArray()['vow']['available'] ?? false) ? RemoteStatus::up() : RemoteStatus::down('VIES reports itself unavailable.');
        });
    }

    protected function createException(
        string $message,
        ?Throwable $previous = null
    ): RuntimeException {
        return new ViesException($message, previous: $previous);
    }

    /**
     * @param string $vatNumber The number with its country prefix, spaces, dots and dashes allowed ("FR 12 345 678 901").
     *
     * @throws ViesException When VIES gives no verdict; a number it rejects is a check, not valid.
     */
    public function check(string $vatNumber): ViesCheck
    {
        [$countryCode, $number] = self::split($vatNumber);

        if (null === $this->cache) {
            return $this->verify($countryCode, $number);
        }

        // Hashed, not concatenated: the number is what the visitor typed, and a
        // PSR-6 key refuses `{}()/\@:`, which would turn a typo into a crash.
        // Stripping those characters instead would let two different questions
        // share one verdict.
        return $this->cache->get(
            'wexample_remote_vies_'.hash('xxh128', $countryCode.$number),
            function (ItemInterface $item) use ($countryCode, $number): ViesCheck {
                $item->expiresAfter(self::CACHE_TTL);

                return $this->verify($countryCode, $number);
            }
        );
    }

    /**
     * A number as VIES reads it: the prefix apart, separators dropped, GR spelled EL.
     *
     * @return array{0: string, 1: string}
     */
    public static function split(string $vatNumber): array
    {
        $clean = strtoupper((string) preg_replace('/[\s.\-]/', '', $vatNumber));
        $prefix = substr($clean, 0, 2);

        return [self::PREFIXES[$prefix] ?? $prefix, substr($clean, 2)];
    }

    /**
     * Unreachable, or a gateway's error page instead of its JSON: no verdict
     * either, raised as the failure of the call it is.
     */
    private function verify(
        string $countryCode,
        string $number
    ): ViesCheck {
        $body = ['countryCode' => $countryCode, 'vatNumber' => $number];

        if (null !== $this->requester) {
            [$body['requesterMemberStateCode'], $body['requesterNumber']] = self::split($this->requester);
        }

        return $this->request('POST', $this->endpoint('/check-vat-number'), ['json' => $body], static function (ResponseInterface $response) use ($countryCode, $number): ViesCheck {
            // VIES reports its errors under HTTP 200 as well as 400 and 500.
            $data = $response->toArray(false);

            if (isset($data['valid'])) {
                return ViesCheck::fromArray($data);
            }

            $error = $data['errorWrappers'][0]['error'] ?? null;

            if (self::ERROR_INVALID_INPUT === $error) {
                return new ViesCheck($countryCode, $number, false, new DateTimeImmutable());
            }

            throw new ViesException(sprintf('VIES gave no verdict on %s%s (HTTP %d): %s.', $countryCode, $number, $response->getStatusCode(), $error ?? 'no error code'), $error);
        });
    }

    private function endpoint(string $path): string
    {
        return rtrim($this->url, '/').$path;
    }
}
