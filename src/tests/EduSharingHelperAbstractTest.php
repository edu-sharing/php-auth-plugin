<?php declare(strict_types=1);

namespace tests;

use EduSharingApiClient\CurlResult;
use EduSharingApiClient\EduSharingHelperAbstract;
use EduSharingApiClient\EduSharingHelperBase;
use EduSharingApiClient\EduSharingNodeHelper;
use EduSharingApiClient\EduSharingNodeHelperConfig;
use EduSharingApiClient\SignatureHandler;
use EduSharingApiClient\UrlHandling;
use EduSharingApiClient\Usage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Class EduSharingHelperAbstractTest
 *
 * Covers the signature headers built by EduSharingHelperAbstract::getSignatureHeaders
 */
class EduSharingHelperAbstractTest extends TestCase
{
    private const APP_ID = 'testApp';

    /**
     * Returns a base mock whose sign() records the signed payload and returns a fixed signature
     */
    private function getBaseMock(?string &$signedPayload = null, int $expectedSignCalls = 1): EduSharingHelperBase&MockObject {
        $baseMock = $this->getMockBuilder(EduSharingHelperBase::class)
            ->setConstructorArgs(['https://www.test.de', 'privateKey', self::APP_ID])
            ->onlyMethods(['handleCurlRequest', 'sign'])
            ->getMock();
        $baseMock->expects($this->exactly($expectedSignCalls))
            ->method('sign')
            ->willReturnCallback(function (string $toSign) use (&$signedPayload): string {
                $signedPayload = $toSign;
                return 'signature';
            });
        $baseMock->registerSignatureHandler(new class implements SignatureHandler {
            public function getAlgorithm(): string {
                return 'SHA1withRSA';
            }
        });
        return $baseMock;
    }

    /**
     * Returns a concrete helper exposing the protected getSignatureHeaders method
     */
    private function getHelper(EduSharingHelperBase $base): EduSharingHelperAbstract {
        return new class($base) extends EduSharingHelperAbstract {
            public function callGetSignatureHeaders(string $signString, ?string $userId = null): array {
                return $this->getSignatureHeaders($signString, userId: $userId);
            }
        };
    }

    /**
     * Returns the value of the header with the given name, or null if it is not present
     */
    private function getHeader(array $headers, string $name): ?string {
        foreach ($headers as $header) {
            [$key, $value] = explode(': ', $header, 2);
            if ($key === $name) {
                return $value;
            }
        }
        return null;
    }

    public function testGetSignatureHeadersWithoutUserIdSignsAppIdSignStringAndTimestamp(): void {
        $signedPayload = null;
        $headers       = $this->getHelper($this->getBaseMock($signedPayload))->callGetSignatureHeaders('ticket');
        $ts            = $this->getHeader($headers, 'X-Edu-App-Ts');

        $this->assertNotNull($ts);
        $this->assertSame(self::APP_ID . 'ticket' . $ts, $signedPayload);
        $this->assertSame($signedPayload, $this->getHeader($headers, 'X-Edu-App-Signed'));
        $this->assertSame('signature', $this->getHeader($headers, 'X-Edu-App-Sig'));
        $this->assertSame(self::APP_ID, $this->getHeader($headers, 'X-Edu-App-Id'));
        $this->assertSame('SHA1withRSA', $this->getHeader($headers, 'X-Edu-App-SignedAlg'));
        $this->assertNull($this->getHeader($headers, 'X-Edu-User-Id'));
    }

    public function testGetSignatureHeadersWithUserIdSendsHeaderAndSignsUserId(): void {
        $signedPayload = null;
        $headers       = $this->getHelper($this->getBaseMock($signedPayload))->callGetSignatureHeaders('ticket', 'user1');
        $ts            = $this->getHeader($headers, 'X-Edu-App-Ts');

        $this->assertSame('user1', $this->getHeader($headers, 'X-Edu-User-Id'));
        $this->assertSame(self::APP_ID . 'ticket' . $ts . ';user=user1', $signedPayload);
        $this->assertSame($signedPayload, $this->getHeader($headers, 'X-Edu-App-Signed'));
    }

    public function testGetSecuredNodeByUsageSendsSignedUserIdOnce(): void {
        $signedPayload = null;
        $sentHeaders   = null;
        $baseMock      = $this->getBaseMock($signedPayload);
        $baseMock->expects($this->once())
            ->method('handleCurlRequest')
            ->willReturnCallback(function (string $url, array $options) use (&$sentHeaders): CurlResult {
                $sentHeaders = $options[CURLOPT_HTTPHEADER];
                return new CurlResult('{"node":{},"jwt":"jwt","signedNode":"signed","signature":"sig"}', 0, ['http_code' => 200]);
            });
        $nodeHelper = new EduSharingNodeHelper($baseMock, new EduSharingNodeHelperConfig(new UrlHandling(true, 'https://endpoint.net')));
        $nodeHelper->getSecuredNodeByUsage(new Usage('nodeId', null, 'containerId', 'resourceId', 'usageId'), 'user1');

        $userIdHeaders = array_filter($sentHeaders, fn(string $h) => str_starts_with($h, 'X-Edu-User-Id: '));
        $this->assertSame(['X-Edu-User-Id: user1'], array_values($userIdHeaders));
        $this->assertSame(self::APP_ID . 'usageId' . $this->getHeader($sentHeaders, 'X-Edu-App-Ts') . ';user=user1', $signedPayload);
        $this->assertSame($signedPayload, $this->getHeader($sentHeaders, 'X-Edu-App-Signed'));
        $this->assertSame('nodeId', $this->getHeader($sentHeaders, 'X-Edu-Usage-Node-Id'));
    }

    /**
     * Parses the query params of a url into an array (keys are kept as-is)
     */
    private function getQueryParams(string $url): array {
        $params = [];
        foreach (explode('&', (string)parse_url($url, PHP_URL_QUERY)) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $params[urldecode($key)] = urldecode($value);
        }
        return $params;
    }

    /**
     * Returns a node helper whose curl requests return the given body and record the sent headers
     */
    private function getNodeHelper(EduSharingHelperBase&MockObject $baseMock, string $body, ?array &$sentHeaders, ?string &$requestedUrl = null): EduSharingNodeHelper {
        $baseMock->expects($this->once())
            ->method('handleCurlRequest')
            ->willReturnCallback(function (string $url, array $options) use (&$sentHeaders, &$requestedUrl, $body): CurlResult {
                $requestedUrl = $url;
                $sentHeaders  = $options[CURLOPT_HTTPHEADER];
                return new CurlResult($body, 0, ['http_code' => 200]);
            });
        return new EduSharingNodeHelper($baseMock, new EduSharingNodeHelperConfig(new UrlHandling(false, '')));
    }

    /**
     * Asserts that the given headers contain exactly one signed X-Edu-User-Id with the given value
     */
    private function assertSignedUserId(array $headers, ?string $signedPayload, string $signString, string $userId): void {
        $userIdHeaders = array_filter($headers, fn(string $h) => str_starts_with($h, 'X-Edu-User-Id: '));
        $this->assertSame(['X-Edu-User-Id: ' . $userId], array_values($userIdHeaders));
        $this->assertSame(self::APP_ID . $signString . $this->getHeader($headers, 'X-Edu-App-Ts') . ';user=' . $userId, $signedPayload);
        $this->assertSame($signedPayload, $this->getHeader($headers, 'X-Edu-App-Signed'));
    }

    public function testGetNodeByUsageRendering2SendsSignedUserId(): void {
        $signedPayload = null;
        $sentHeaders   = null;
        $requestedUrl  = null;
        $nodeHelper    = $this->getNodeHelper($this->getBaseMock($signedPayload), '{"node":{}}', $sentHeaders, $requestedUrl);
        $nodeHelper->getNodeByUsage(new Usage('nodeId', null, 'containerId', 'resourceId', 'usageId'), userId: 'user1', rendering2: true);

        $this->assertStringContainsString('/rest/node/v1/nodes/-home-/nodeId/metadata', $requestedUrl);
        $this->assertSignedUserId($sentHeaders, $signedPayload, 'usageId', 'user1');
    }

    public function testGetNodeByUsageLegacySendsSignedUserId(): void {
        $signedPayload = null;
        $sentHeaders   = null;
        $requestedUrl  = null;
        $nodeHelper    = $this->getNodeHelper($this->getBaseMock($signedPayload), '{"node":{}}', $sentHeaders, $requestedUrl);
        $nodeHelper->getNodeByUsage(new Usage('nodeId', null, 'containerId', 'resourceId', 'usageId'), userId: 'user1');

        $this->assertStringContainsString('/rest/rendering/v1/details/-home-/nodeId', $requestedUrl);
        $this->assertSignedUserId($sentHeaders, $signedPayload, 'usageId', 'user1');
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function rendering2Provider(): array {
        return ['legacy' => [false], 'rendering2' => [true]];
    }

    #[DataProvider('rendering2Provider')]
    public function testGetRedirectUrlContainsSignedUserIdAndPassesItToNodeRequest(bool $rendering2): void {
        $signedPayload = null;
        $sentHeaders   = null;
        // sign() is called twice: once for the redirect url params, once for the node request
        $nodeHelper    = $this->getNodeHelper(
            $this->getBaseMock($signedPayload, 2),
            '{"node":{"downloadUrl":"https://repo.test/download?x=1"}}',
            $sentHeaders
        );
        $url    = $nodeHelper->getRedirectUrl('download', new Usage('nodeId', null, 'containerId', 'resourceId', 'usageId'), userId: 'user1', rendering2: $rendering2);
        $params = $this->getQueryParams($url);

        $this->assertStringStartsWith('https://repo.test/download?', $url);
        $this->assertSame('user1', $params['X-Edu-User-Id'] ?? null);
        $this->assertSame(self::APP_ID . 'usageId' . $params['X-Edu-App-Ts'] . ';user=user1', $params['X-Edu-App-Signed'] ?? null);
        $this->assertSignedUserId($sentHeaders, $signedPayload, 'usageId', 'user1');
    }

    public function testGetRedirectUrlWithoutUserIdContainsNoUserId(): void {
        $signedPayload = null;
        $sentHeaders   = null;
        $nodeHelper    = $this->getNodeHelper(
            $this->getBaseMock($signedPayload, 2),
            '{"node":{"downloadUrl":"https://repo.test/download"}}',
            $sentHeaders
        );
        $params = $this->getQueryParams($nodeHelper->getRedirectUrl('download', new Usage('nodeId', null, 'containerId', 'resourceId', 'usageId')));

        $this->assertArrayNotHasKey('X-Edu-User-Id', $params);
        $this->assertSame(self::APP_ID . 'usageId' . $params['X-Edu-App-Ts'], $params['X-Edu-App-Signed']);
    }

    public function testGetPreviewSendsSignedUserId(): void {
        $signedPayload = null;
        $sentHeaders   = null;
        $nodeHelper    = $this->getNodeHelper($this->getBaseMock($signedPayload), 'binary', $sentHeaders);
        $nodeHelper->getPreview(new Usage('nodeId', null, 'containerId', 'resourceId', 'usageId'), userid: 'user1');

        $this->assertSignedUserId($sentHeaders, $signedPayload, 'usageId', 'user1');
    }

    public function testGetPreviewUrlContainsSignedUserId(): void {
        $signedPayload = null;
        $baseMock      = $this->getBaseMock($signedPayload);
        $baseMock->expects($this->never())->method('handleCurlRequest');
        $nodeHelper = new EduSharingNodeHelper($baseMock, new EduSharingNodeHelperConfig(new UrlHandling(false, '')));
        $params     = $this->getQueryParams($nodeHelper->getPreviewUrl(new Usage('nodeId', null, 'containerId', 'resourceId', 'usageId'), userId: 'user1'));

        $this->assertSame('user1', $params['X-Edu-User-Id'] ?? null);
        $this->assertSame(self::APP_ID . 'usageId' . $params['X-Edu-App-Ts'] . ';user=user1', $params['X-Edu-App-Signed'] ?? null);
        $this->assertSame($signedPayload, $params['X-Edu-App-Signed']);
    }

    public function testGetRedirectUrlAdditionalParamsCannotOverrideSignedParams(): void {
        $signedPayload = null;
        $sentHeaders   = null;
        $nodeHelper    = $this->getNodeHelper(
            $this->getBaseMock($signedPayload, 2),
            '{"node":{"downloadUrl":"https://repo.test/download"}}',
            $sentHeaders
        );
        $url = $nodeHelper->getRedirectUrl(
            'download',
            new Usage('nodeId', null, 'containerId', 'resourceId', 'usageId'),
            ['X-Edu-User-Id' => 'attacker', 'X-Edu-App-Signed' => 'forged', 'foo' => 'bar baz'],
            'user1'
        );

        $this->assertSame(1, substr_count($url, 'X-Edu-User-Id='));
        $this->assertSame(1, substr_count($url, 'X-Edu-App-Signed='));
        $params = $this->getQueryParams($url);
        $this->assertSame('user1', $params['X-Edu-User-Id']);
        $this->assertSame(self::APP_ID . 'usageId' . $params['X-Edu-App-Ts'] . ';user=user1', $params['X-Edu-App-Signed']);
        $this->assertSame('bar baz', $params['foo']);
    }
}
