<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement\Unzer;

use CurlHandle;
use RuntimeException;
use UnzerSDK\Adapter\HttpAdapterInterface;
use UnzerSDK\Exceptions\UnzerApiException;
use UnzerSDK\Services\EnvironmentService;
use UnzerSDK\Unzer;

/**
 * The Unzer SDK's own `CurlAdapter` (SDK v4.0.1), with a connect timeout
 * and a total timeout of our choosing (0.24.0).
 *
 * The SDK takes its timeout from `$_SERVER['UNZER_PAPI_TIMEOUT']` alone,
 * one number for connect and total alike, 60 s when unset — a process-wide
 * variable is no way to configure a library under Octane. Its supported
 * extension point is an `HttpAdapterInterface` handed to
 * `HttpService::setHttpAdapter()`, which every request goes through
 * (`ResourceService::send()`), Paypage v2 included. The SDK adapter's options
 * are private, so this is a copy of it rather than a subclass: every cURL
 * option below matches it except the two timeouts.
 *
 * It does not retry. Unzer's API takes no idempotency key and the SDK sends
 * none, so a second attempt at a cancellation whose answer was lost could
 * refund the payer twice. A failed transfer throws `UnzerApiException`,
 * exactly as the SDK's adapter does, so `UnzerSettlementAdapter`'s existing
 * translation of a failed refund still applies.
 */
final class TimeBoundCurlAdapter implements HttpAdapterInterface
{
    private ?CurlHandle $request = null;

    /**
     * The HTTP status of the last answer (#749): the SDK throws away the status when it turns an error answer into
     * `UnzerApiException`, so whoever has to tell "Unzer said no" from "Unzer failed" reads it here. Null until an
     * answer came; reset on every `init()`.
     */
    public private(set) ?int $lastHttpStatus = null;

    public function __construct(
        public readonly int $connectSeconds,
        public readonly int $totalSeconds,
    ) {
        if (! extension_loaded('curl')) {
            throw new RuntimeException('Connection error php-curl not installed');
        }
    }

    public function init(string $url, ?string $payload = null, string $httpMethod = HttpAdapterInterface::REQUEST_GET): void
    {
        $this->lastHttpStatus = null;
        $this->request = curl_init($url) ?: throw new RuntimeException('cURL could not be initialised for the Unzer API.');
        $this->setOption(CURLOPT_HEADER, 0);
        $this->setOption(CURLOPT_FAILONERROR, false);
        $this->setOption(CURLOPT_TIMEOUT, $this->totalSeconds);
        $this->setOption(CURLOPT_CONNECTTIMEOUT, $this->connectSeconds);
        $this->setOption(CURLOPT_HTTP200ALIASES, [400]);
        $this->setOption(CURLOPT_CUSTOMREQUEST, $httpMethod);
        $this->setOption(CURLOPT_RETURNTRANSFER, 1);
        $this->setOption(CURLOPT_SSL_VERIFYPEER, 1);
        $this->setOption(CURLOPT_SSL_VERIFYHOST, 2);
        $this->setOption(CURLOPT_VERBOSE, EnvironmentService::isCurlVerbose());
        $this->setOption(CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);

        if (in_array($httpMethod, [
            HttpAdapterInterface::REQUEST_POST,
            HttpAdapterInterface::REQUEST_PUT,
            HttpAdapterInterface::REQUEST_PATCH,
        ], true)) {
            $this->setOption(CURLOPT_POSTFIELDS, $payload);
        }
    }

    /**
     * @throws UnzerApiException on any transfer failure, a timeout included.
     */
    public function execute(): ?string
    {
        $response = curl_exec($this->handle());
        $errorNumber = curl_errno($this->handle());

        if ($errorNumber === 0) {
            return is_string($response) ? $response : null;
        }

        throw new UnzerApiException($errorNumber === CURLE_OPERATION_TIMEDOUT
            ? 'Timeout: The Payment API seems to be not available at the moment!'
            : curl_error($this->handle()).' (curl_errno: '.$errorNumber.').');
    }

    public function getResponseCode(): string
    {
        $status = (int) curl_getinfo($this->handle(), CURLINFO_HTTP_CODE);
        $this->lastHttpStatus = $status > 0 ? $status : null;

        return (string) $status;
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function setHeaders(array $headers): void
    {
        $lines = [];

        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }

        $this->setOption(CURLOPT_HTTPHEADER, $lines);
    }

    /**
     * The SDK's adapter ignores the argument too and always sends its own
     * SDK type.
     *
     * @param  mixed  $userAgent
     */
    public function setUserAgent($userAgent): void
    {
        $this->setOption(CURLOPT_USERAGENT, Unzer::SDK_TYPE);
    }

    private function setOption(int $name, mixed $value): void
    {
        curl_setopt($this->handle(), $name, $value);
    }

    private function handle(): CurlHandle
    {
        return $this->request ?? throw new RuntimeException('The Unzer HTTP adapter was used before init().');
    }
}
