<?php

declare(strict_types=1);

namespace Dleno\AliSdkAop\Tests;

use Dleno\AliSdkAop\AlipayConfig;
use Dleno\AliSdkAop\AopCertClient;
use Dleno\AliSdkAop\AopClient;
use Dleno\AliSdkAop\Request\AlipayTradeAppPayRequest;
use Dleno\AliSdkAop\Request\AlipayTradeQueryRequest;
use Dleno\AliSdkAop\Request\AlipayTradeWapPayRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 普通公钥模式与证书模式的常用调用，不联网（网关应答由测试替身返回）。
 * 所有错误级别（含 E_DEPRECATED）都按异常处理，与 Hyperf 等框架的错误处理方式一致。
 */
class AopClientTest extends TestCase
{
    private static array $keys = [];

    public static function setUpBeforeClass(): void
    {
        $root = self::newKey();
        $rootCert = openssl_csr_sign(openssl_csr_new(['commonName' => 'root'], $root), null, $root, 3, [], 1);
        openssl_x509_export($rootCert, $rootPem);
        $certs = [];
        foreach (['app', 'ali'] as $i => $name) {
            $key = self::newKey();
            $cert = openssl_csr_sign(openssl_csr_new(['commonName' => $name], $key), $rootCert, $root, 3, [], $i + 2);
            openssl_x509_export($cert, $pem);
            $certs[$name] = [$key, $pem];
        }
        self::$keys = ['root' => $rootPem, 'app' => $certs['app'], 'ali' => $certs['ali']];
    }

    protected function setUp(): void
    {
        set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0): bool {
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    public static function modeProvider(): array
    {
        return ['公钥模式' => [false], '证书模式' => [true]];
    }

    #[DataProvider('modeProvider')]
    public function testExecuteAndVerifyResponse(bool $useCert): void
    {
        $client = $this->client($useCert);
        $request = new AlipayTradeQueryRequest();
        $request->setBizContent(json_encode(['out_trade_no' => 'O1']));

        $result = $client->execute($request);

        $this->assertSame('10000', $result->alipay_trade_query_response->code);
        $this->assertStringStartsWith('https://openapi.alipay.com/gateway.do?', $client->lastUrl);
        $this->assertStringContainsString('sign=', $client->lastUrl);
    }

    #[DataProvider('modeProvider')]
    public function testSdkAndPageExecute(bool $useCert): void
    {
        $client = $this->client($useCert);
        $request = new AlipayTradeAppPayRequest();
        $request->setBizContent('{"out_trade_no":"O1","total_amount":"0.01","subject":"t"}');
        $request->setNotifyUrl('https://example.com/notify');
        $this->assertStringContainsString('sign=', $client->sdkExecute($request));

        $request = new AlipayTradeWapPayRequest();
        $request->setBizContent('{"out_trade_no":"O1","total_amount":"0.01","subject":"t"}');
        $this->assertStringContainsString('sign=', $client->pageExecute($request, 'GET'));
        $this->assertStringContainsString('<form', $client->pageExecute($request, 'POST'));
    }

    #[DataProvider('modeProvider')]
    public function testRsaCheckV1(bool $useCert): void
    {
        $client = $this->client($useCert);
        $params = ['app_id' => '2021000000000000', 'charset' => 'utf-8', 'out_trade_no' => 'O1', 'sign_type' => 'RSA2', 'trade_status' => 'TRADE_SUCCESS'];
        $content = [];
        foreach ($params as $k => $v) {
            if ($k !== 'sign_type') {
                $content[] = "{$k}={$v}";
            }
        }
        openssl_sign(implode('&', $content), $sign, self::$keys['ali'][0], OPENSSL_ALGO_SHA256);
        $params['sign'] = base64_encode($sign);

        $this->assertTrue($client->rsaCheckV1($params, null, 'RSA2'));
        $params['out_trade_no'] = 'O2';
        $this->assertFalse($client->rsaCheckV1($params, null, 'RSA2'));
    }

    /**
     * 值为 null 时不能触发 E_DEPRECATED；拼接结果与 PHP 7.4 下的原有行为一致（该方法本来就不跳过空值）。
     */
    public function testGetSignContentWithNullParam(): void
    {
        $content = (new AopClient())->getSignContent(['b' => 'x', 'a' => null, 'c' => '']);

        $this->assertSame('a=&b=x&c=', $content);
    }

    /**
     * 原始 curl 拼 POST 参数时，值为 null 也不能触发 E_DEPRECATED；
     * 连接一个本机不监听的端口，只验证参数编码阶段不报错、最终按连接失败抛出普通异常。
     */
    #[DataProvider('modeProvider')]
    public function testCurlWithNullPostField(bool $useCert): void
    {
        $client = $useCert ? new RawCertClient() : new RawClient();

        $caught = null;
        try {
            $client->callCurl('http://127.0.0.1:9/', ['a' => null, 'b' => 'x']);
        } catch (\ErrorException $e) {
            $this->fail('unexpected PHP error: ' . $e->getMessage());
        } catch (\Exception $e) {
            $caught = $e;
        }
        // 断言放在 try 之外，避免 PHPUnit 的断言失败异常被上面的 catch (\Exception) 吞掉
        $this->assertNotNull($caught, 'expected connection failure');
        // 只接受 curl 连接失败抛出的异常：SDK 用 curl_errno 判断后 throw new \Exception(curl_error(), 0)
        $this->assertSame(\Exception::class, get_class($caught));
        $this->assertSame(0, $caught->getCode());
        $this->assertNotSame('', $caught->getMessage());
    }

    /**
     * 证书模式：应答验签不过（如伪造或支付宝换证）时 SDK 会补下载支付宝公钥证书；
     * 补下载通信失败（超时、断网）时 execute() 必须返回 false，不能把未经验证的应答当作正常结果返回。
     */
    public function testCertModeReturnsFalseWhenCertDownloadFails(): void
    {
        $client = $this->client(true);
        $forged = new ForgedCertClient();
        foreach (get_object_vars($client) as $k => $v) {
            $forged->{$k} = $v;
        }
        $forged->aliKey = self::newKey(); //用另一把私钥签名：验签一定失败
        $request = new AlipayTradeQueryRequest();
        $request->setBizContent(json_encode(['out_trade_no' => 'O1']));

        $this->assertFalse($forged->execute($request));
        $this->assertStringContainsString('alipay.open.app.alipaycert.download', $forged->lastUrl, 'cert download was attempted');
    }

    private function client(bool $useCert): AopClient|AopCertClient
    {
        openssl_pkey_export(self::$keys['app'][0], $appPem);
        $aliPub = openssl_pkey_get_details(self::$keys['ali'][0])['key'];
        $config = new AlipayConfig();
        $config->setServerUrl('https://openapi.alipay.com/gateway.do');
        $config->setAppId('2021000000000000');
        $config->setFormat('json');
        $config->setCharset('utf-8');
        $config->setSignType('RSA2');
        $config->setPrivateKey(self::strip($appPem));
        $config->setAlipayPublicKey(self::strip($aliPub));
        if ($useCert) {
            $config->setAppCertContent(self::$keys['app'][1]);
            $config->setAlipayPublicCertContent(self::$keys['ali'][1]);
            $config->setRootCertContent(self::$keys['root']);
            $client = new CannedCertClient($config);
        } else {
            $client = new CannedClient($config);
        }
        $client->aliKey = self::$keys['ali'][0];
        return $client;
    }

    private static function newKey(): \OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }

    private static function strip(string $pem): string
    {
        return preg_replace('/-----[^-]+-----|\s/', '', $pem);
    }
}

trait CannedResponse
{
    public $aliKey;

    public string $lastUrl = '';

    protected function curl($url, $postFields = null)
    {
        $this->lastUrl = $url;
        $node = json_encode(['code' => '10000', 'msg' => 'Success', 'trade_no' => 'T1', 'out_trade_no' => 'O1']);
        openssl_sign($node, $sign, $this->aliKey, OPENSSL_ALGO_SHA256);
        return '{"alipay_trade_query_response":' . $node . ',"sign":"' . base64_encode($sign) . '"}';
    }
}

class CannedClient extends AopClient
{
    use CannedResponse;
}

class CannedCertClient extends AopCertClient
{
    use CannedResponse;
}

/**
 * 网关应答带 alipay_cert_sn 且签名不对；补下载证书的请求按通信失败抛异常。
 */
class ForgedCertClient extends AopCertClient
{
    public $aliKey;

    public string $lastUrl = '';

    protected function curl($url, $postFields = null)
    {
        $this->lastUrl = $url;
        if (str_contains((string) $url, 'alipay.open.app.alipaycert.download')) {
            throw new \Exception('Operation timed out', 28);
        }
        $node = json_encode(['code' => '10000', 'msg' => 'Success', 'trade_no' => 'T1', 'out_trade_no' => 'O1']);
        openssl_sign($node, $sign, $this->aliKey, OPENSSL_ALGO_SHA256);
        return '{"alipay_trade_query_response":' . $node . ',"alipay_cert_sn":"0123456789abcdef","sign":"' . base64_encode($sign) . '"}';
    }
}

trait CallCurl
{
    public function callCurl(string $url, array $postFields)
    {
        return $this->curl($url, $postFields);
    }
}

class RawClient extends AopClient
{
    use CallCurl;
}

class RawCertClient extends AopCertClient
{
    use CallCurl;
}
