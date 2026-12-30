<?php

namespace YangSheep\AdminMenu\Vendor\WebAuthn\Attestation;

defined( 'ABSPATH' ) || exit;

use YangSheep\AdminMenu\Vendor\WebAuthn\WebAuthnException;
use YangSheep\AdminMenu\Vendor\WebAuthn\CBOR\CborDecoder;
use YangSheep\AdminMenu\Vendor\WebAuthn\Binary\ByteBuffer;

/**
 * @author Lukas Buchs
 *
 * 內附於 YS Admin Menu 的修改版（lbuchs/WebAuthn v2.2.0，MIT，授權全文見同目錄 LICENSE）。
 * 改了什麼：換命名空間；只留「不驗裝置證明」（none）的登錄與登入核對；其餘見每一處的「修改」註解。
 * @license https://github.com/lbuchs/WebAuthn/blob/master/LICENSE MIT
 */
final class AttestationObject {
    private $_authenticatorData;

    public function __construct($binary) {
        $enc = CborDecoder::decode($binary);
        // validation
        if (!\is_array($enc) || !\array_key_exists('fmt', $enc) || !is_string($enc['fmt'])) {
            throw new WebAuthnException('invalid attestation format', WebAuthnException::INVALID_DATA);
        }

        if (!\array_key_exists('attStmt', $enc) || !\is_array($enc['attStmt'])) {
            throw new WebAuthnException('invalid attestation format (attStmt not available)', WebAuthnException::INVALID_DATA);
        }

        if (!\array_key_exists('authData', $enc) || !\is_object($enc['authData']) || !($enc['authData'] instanceof ByteBuffer)) {
            throw new WebAuthnException('invalid attestation format (authData not available)', WebAuthnException::INVALID_DATA);
        }

        // 修改：只收 none。登錄時向瀏覽器要的就是 none，不驗裝置廠牌，也就不需要其他六種格式與憑證檔。
        if ($enc['fmt'] !== 'none' || $enc['attStmt'] !== []) {
            throw new WebAuthnException('unsupported attestation format', WebAuthnException::INVALID_DATA);
        }

        $this->_authenticatorData = new AuthenticatorData($enc['authData']->getBinaryString());
    }

    /**
     * returns the attestation public key in PEM format
     * @return AuthenticatorData
     */
    public function getAuthenticatorData() {
        return $this->_authenticatorData;
    }

    /**
     * checks if the RpId-Hash is valid
     * @param string$rpIdHash
     * @return bool
     */
    public function validateRpIdHash($rpIdHash) {
        return $rpIdHash === $this->_authenticatorData->getRpIdHash();
    }
}
