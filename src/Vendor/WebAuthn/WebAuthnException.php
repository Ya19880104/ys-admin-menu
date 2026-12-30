<?php
namespace YangSheep\AdminMenu\Vendor\WebAuthn;

defined( 'ABSPATH' ) || exit;


/**
 * @author Lukas Buchs
 *
 * 內附於 YS Admin Menu 的修改版（lbuchs/WebAuthn v2.2.0，MIT，授權全文見同目錄 LICENSE）。
 * 改了什麼：換命名空間；只留「不驗裝置證明」（none）的登錄與登入核對；其餘見每一處的「修改」註解。
 * @license https://github.com/lbuchs/WebAuthn/blob/master/LICENSE MIT
 */
class WebAuthnException extends \Exception {
    const INVALID_DATA = 1;
    const INVALID_TYPE = 2;
    const INVALID_CHALLENGE = 3;
    const INVALID_ORIGIN = 4;
    const INVALID_RELYING_PARTY = 5;
    const INVALID_SIGNATURE = 6;
    const INVALID_PUBLIC_KEY = 7;
    const CERTIFICATE_NOT_TRUSTED = 8;
    const USER_PRESENT = 9;
    const USER_VERIFICATED = 10;
    const SIGNATURE_COUNTER = 11;
    const CRYPTO_STRONG = 13;
    const BYTEBUFFER = 14;
    const CBOR = 15;
    const ANDROID_NOT_TRUSTED = 16;

    public function __construct($message = "", $code = 0, $previous = null) {
        parent::__construct($message, $code, $previous);
    }
}
