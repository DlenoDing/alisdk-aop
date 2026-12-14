官方alipay-sdk-php-all重新封装（namespace）2022-09-23

## 网关请求

v1.0.6 起 `AopClient` / `AopCertClient` 的网关请求：

- 校验服务端证书和主机名（`AopClient` 之前不校验）。使用系统 CA，运行环境须安装 ca-certificates。
- 超时：`$connectTimeout`（默认 5 秒）、`$timeout`（默认 30 秒），可在实例上改。超时和其他通讯失败一样，`execute()` 记通讯错误日志并返回 `false`。
- `AopCertClient` 应答验签不过时会补下载支付宝公钥证书；补下载通讯失败时 `execute()` 返回 `false`（之前忽略，把未经验证的应答照常返回）。
