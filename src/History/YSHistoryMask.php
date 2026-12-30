<?php
/**
 * 寫入前的遮蔽（v1.13.0）：所有來源都經過這一關，來源自己不處理。
 *
 * 三種處理：
 * - 秘密（密碼、金鑰、權杖、驗證碼、卡號）：只留欄位名稱，內容一律不存。欄位名稱看起來像的就算，寧可少記。
 * - 顧客的個人資料（姓名、電話、地址、Email）：只留欄位名稱。
 * - 後台帳號的 Email：前後都留，中間遮掉。改 Email 可能是帳號被接管的徵兆，要看得出改過。
 *
 * 事件用 people 說明是誰的資料：customer（預設，最嚴）、staff（後台帳號）、none（網站自己的設定，例如商店地址）。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

defined( 'ABSPATH' ) || exit;

final class YSHistoryMask {

	/** 一個值最多存幾個字；事件列在 long 裡的欄位可以到 LONG_MAX。 */
	public const VALUE_MAX = 500;
	public const LONG_MAX  = 2000;

	/** 一筆事件最多存幾個欄位的前後值，其餘只留欄位名稱。 */
	public const FIELDS_MAX = 60;

	/** 只留名稱的欄位最多列幾個，其餘只記還有幾個。 */
	public const NAMES_MAX = 200;

	/** 陣列最多往下幾層、每層最多幾項：物件會互相參照，不設上限就停不下來。 */
	private const DEPTH_MAX = 5;
	private const ITEMS_MAX = 100;

	/** 一個值從頭到尾最多看幾項：存下來的最多兩千字，再多也放不進去。 */
	private const TOTAL_MAX = 1000;

	private static int $total = 0;

	/** 秘密的欄位名稱：整段是這個字（先轉成小寫、用底線分段再比）。 */
	private const SECRET_WORD = '/(^|_)(pass|pwd|pw|key|keys|auth|authorization|bearer|jwt|signature|sign|sig|hash|iv|salt|otp|totp|pin|cvv|cvc|csc|pan|cookie|cookies|session|sessions|license|licence|certificate|cert|activation|private$|(credit|debit|bank|payment)_cards?)(_|$)|^cards?$/';

	/** 秘密的欄位名稱：名稱裡任何地方有這些字就算（很多外掛的欄位名稱連在一起寫，例如 hashkey、smtppassword）。 */
	private const SECRET_PART = '/passw|passphrase|passcode|passkey|secret|token|nonce|credential|(api|hash|private|secret|access|merchant|encrypt\w{0,8}|licen[sc]e|activation)_?key|hash_?iv|(verif\w{0,8}|recovery|backup|security|reset|access|login|sms|one_?time|api|auth|check|trade)_?codes?(_|$)|pwd(_|$)|(db|ftp|smtp|mail|user|login|admin)pw(_|$)|api_?login|(priv|pub|public|sign|webhook|shop|store|mch|aes|des|rsa|md5|app|partner|client|server|channel|user|master|crypto?|enc|dec|gateway|pay|payment|test|live|sandbox|prod|site|service|account|admin|auth|ssh|trans|transaction|terminal|security|session|cipher|vendor|member|trade|system|sys)keys?(_|$)|(card|cc)_?(no|num|number|holder|exp\w{0,6}|last_?4|first_?6)(_|$)/';

	/** 中文的欄位名稱。 */
	private const SECRET_ZH   = '/密碼|金鑰|密鑰|私鑰|權杖|驗證碼|安全碼|備援碼|卡號|憑證|密語|通關碼|通行碼|口令|授權碼|交易碼|檢查碼/u';
	private const PERSONAL_ZH = '/姓名|稱呼|電話|手機|地址|信箱|郵件|生日|身分證|統編|統一編號|收件人|載具/u';

	/** 名稱裡有上面的字、但不是秘密的：先把這一段拿掉再比，其餘的字照樣算（signup_password 仍然是密碼）。 */
	private const HARMLESS = '/(^|_)((meta|sort|primary|field)_key|key_(visual|features?|points?)|session_(length|timeout|lifetime|expir[a-z]*)|licen[sc]e_(type|status|plan|expir[a-z]*)|(max|min|total)_sessions?|sessions?_(limit|count)|(currency|plus|minus|percent)_sign|sign_(in|out|up|off)|signup)(?=_|$)/';

	/** 個人資料的欄位名稱。 */
	private const PERSONAL_WORD = '/(^|_)(name|nicename|company|fax|tel|mail|address|addr|street|city|district|state|postal|zip|birth|gender|id_number|identity|tax_id|vat|ubn|carrier|recipient|receiver|contact|buyer|line_id|ip|user_login|customer_(note|message)|order_comments?)(_|\d|$)/';
	private const PERSONAL_PART = '/e_?mail|phone|mobile|(first|last|full|real|user|nick|display|family|given)_?name|(post|zip)_?code|birth_?da(y|te)/';

	/** 內容本身就認得出來的金鑰。 */
	private const SECRET_VALUE = '/-----BEGIN .*|\b(?:sk|pk|rk|whsec|ck|cs)_[A-Za-z0-9_]{12,}|\bsk-[A-Za-z0-9_-]{20,}|\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_.-]*|\$(?:2[aby]|P|argon2\w*|wp)\$[^\s"\'<>]*|\bya29\.[A-Za-z0-9_-]*|\b1\/\/0[A-Za-z0-9_-]{20,}|\bAKIA[0-9A-Z]{12,}|\bAIza[A-Za-z0-9_-]{30,}|\b(?:gh[pousr]_|github_pat_)[A-Za-z0-9_]{20,}|\bxox[a-z]-[A-Za-z0-9-]{10,}|\bSG\.[A-Za-z0-9_-]{16,}\.[A-Za-z0-9_-]*|(?<!\d)\d{8,12}:[A-Za-z0-9_-]{32,}|hooks\.slack\.com\/services\/[^\s"\'<>]+|discord(?:app)?\.com\/api\/webhooks\/[^\s"\'<>]+/s';

	/**
	 * 把事件的 changes／fields／args／文字處理成可以存的樣子。
	 *
	 * @param array<string,mixed> $event YSHistory::record() 收到的事件。
	 * @return array{changes:array<string,array{0:mixed,1:mixed}>,fields:string[],marks:array<string,array{0:string,1:string}>,args:array<string,mixed>,label:string,text:string,more:int}
	 *         marks：每個有變的欄位的新舊指紋，只在這個請求裡用（合併時判斷有沒有改回來），不存。
	 */
	public static function apply( array $event ): array {
		$people  = in_array( $event['people'] ?? '', [ 'staff', 'none' ], true ) ? (string) $event['people'] : 'customer';
		$long    = array_flip( array_filter( (array) ( $event['long'] ?? [] ), 'is_string' ) );
		$changes = [];
		$names   = [];
		$marks   = [];

		foreach ( (array) ( $event['changes'] ?? [] ) as $raw => $pair ) {
			$field = self::field_name( $raw );
			if ( '' === $field || ! is_array( $pair ) ) {
				continue;
			}
			$old = $pair[0] ?? null;
			$new = $pair[1] ?? null;
			// 用原值比，不用處理過的：遮蔽或截短之後兩邊可能長一樣，那是「有變、但看不出內容」，不是沒變。
			if ( is_scalar( $old ) && $old === $new ) {
				continue;
			}
			$mark = [ YSHistoryDiff::mark( $old ), YSHistoryDiff::mark( $new ) ];
			if ( $mark[0] === $mark[1] ) {
				continue;
			}
			$marks[ $field ] = $mark;
			$pair            = count( $changes ) < self::FIELDS_MAX
				? self::pair( (string) $raw, $old, $new, isset( $long[ $raw ] ) ? self::LONG_MAX : self::VALUE_MAX, $people )
				: null;
			if ( null === $pair ) {
				$names[ $field ] = true;
			} else {
				$changes[ $field ] = $pair;
			}
		}
		foreach ( (array) ( $event['fields'] ?? [] ) as $field ) {
			$field = self::field_name( $field );
			if ( '' !== $field && ! isset( $changes[ $field ] ) ) {
				$names[ $field ] = true;
				unset( $marks[ $field ] );
			}
		}

		$args = [];
		foreach ( array_slice( (array) ( $event['args'] ?? [] ), 0, 20, true ) as $raw => $value ) {
			$key = self::field_name( $raw );
			if ( '' === $key || self::hides( (string) $raw, $value, $people ) ) {
				continue;
			}
			if ( ! self::looks_secret( $value ) ) {
				$args[ $key ] = self::value( $value, self::VALUE_MAX, $people );
			}
		}

		$names = array_map( 'strval', array_keys( $names ) );
		return [
			'changes' => $changes,
			'fields'  => array_slice( $names, 0, self::NAMES_MAX ),
			'marks'   => $marks,
			'args'    => $args,
			'label'   => YSHistoryContext::cut( self::scrub( self::plain( $event['object_label'] ?? '', 191 ), 'customer' === $people ? 'staff' : $people ), 191 ),
			'text'    => YSHistoryContext::cut( self::scrub( self::plain( $event['text'] ?? '', 300 ), $people ), 300 ),
			'more'    => max( 0, count( $names ) - self::NAMES_MAX ),
		];
	}

	/** 判斷過的欄位名稱：一次改幾千個商品時，同樣的幾個欄位不用每次重算。 @var array<string,array{0:bool,1:bool}> */
	private static array $names = [];

	/** 欄位名稱是不是秘密。 */
	public static function is_secret_name( string $field ): bool {
		$name = trim( (string) preg_replace( self::HARMLESS, '$1', self::snake( $field ) ), '_' );
		return 1 === preg_match( self::SECRET_WORD, $name ) || 1 === preg_match( self::SECRET_PART, $name ) || 1 === preg_match( self::SECRET_ZH, $field );
	}

	/** 欄位名稱是不是個人資料。 */
	public static function is_personal_name( string $field ): bool {
		$name = self::snake( $field );
		return 1 === preg_match( self::PERSONAL_WORD, $name ) || 1 === preg_match( self::PERSONAL_PART, $name ) || 1 === preg_match( self::PERSONAL_ZH, $field );
	}

	/** 內容本身看起來就是金鑰或權杖（欄位名稱看不出來時的第二道）。 @param mixed $value */
	public static function looks_secret( $value ): bool {
		if ( ! is_string( $value ) || strlen( $value ) < 12 ) {
			return false;
		}
		$value = substr( $value, 0, 20000 ); // 之後的部分本來就不會存
		return 1 === preg_match( self::SECRET_VALUE, $value ) || 1 === preg_match( '/^[a-f0-9]{32,}$/iD', $value ) || self::is_random( $value );
	}

	/** 遮住 Email 中間：yang@example.com → y***g@example.com。 */
	public static function email( string $email ): string {
		$at = strrpos( $email, '@' );
		if ( false === $at || $at < 1 ) {
			return $email;
		}
		$user = substr( $email, 0, $at );
		$tail = strlen( $user ) > 2 ? substr( $user, -1 ) : '';
		return substr( $user, 0, 1 ) . '***' . $tail . substr( $email, $at );
	}

	/**
	 * 一個欄位的前後值換成可以存的樣子；不能存內容、或存了也看不出差別時回 null，只留欄位名稱。
	 *
	 * @param mixed $old
	 * @param mixed $new
	 * @return null|array{0:mixed,1:mixed}
	 */
	private static function pair( string $field, $old, $new, int $max, string $people ): ?array {
		foreach ( [ $old, $new ] as $value ) {
			if ( self::hides( $field, $value, $people ) || self::looks_secret( $value ) ) {
				return null;
			}
		}
		$pair = [ self::value( $old, $max, $people ), self::value( $new, $max, $people ) ];
		return YSHistoryDiff::same( $pair[0], $pair[1] ) ? null : $pair;
	}

	/**
	 * 這個欄位的內容要不要藏。只是開關的（是、否、空的）不藏：「停用應用程式密碼：關 → 開」看得到比較有用，裡面也不可能有秘密。
	 *
	 * @param mixed $value
	 */
	private static function hides( string $field, $value, string $people ): bool {
		if ( null === $value || [] === $value || is_bool( $value ) || ( is_scalar( $value ) && in_array( strtolower( (string) $value ), [ '', '0', '1', 'yes', 'no', 'on', 'off', 'true', 'false' ], true ) ) ) {
			return false;
		}
		if ( ! isset( self::$names[ $field ] ) ) {
			self::$names           = count( self::$names ) < 1000 ? self::$names : [];
			self::$names[ $field ] = [ self::is_secret_name( $field ), self::is_personal_name( $field ) ];
		}
		return self::$names[ $field ][0] || ( 'customer' === $people && self::$names[ $field ][1] );
	}

	/**
	 * 40 個字以上、英文大小寫與數字混在一起、又不像用連字號接起來的一般單字：當成權杖。
	 * 看相鄰兩個字的種類（大寫、小寫、數字）常不常換：隨機產生的大約六成會換，商品代號與檔名大約三四成。
	 */
	private static function is_random( string $value ): bool {
		if ( 1 !== preg_match( '#^[A-Za-z0-9+/_=-]{40,}$#D', $value ) ) {
			return false;
		}
		$kinds = strtr( (string) preg_replace( '/[^A-Za-z0-9]/', '', substr( $value, 0, 400 ) ), 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789', str_repeat( 'A', 26 ) . str_repeat( 'a', 26 ) . str_repeat( '0', 10 ) );
		if ( ! str_contains( $kinds, 'A' ) || ! str_contains( $kinds, 'a' ) || ! str_contains( $kinds, '0' ) ) {
			return false;
		}
		$pairs = strlen( $kinds ) - 1;
		$turns = strlen( (string) preg_replace( '/(.)\1*/', '$1', $kinds ) ) - 1;
		$words = preg_match_all( '#[/_-]#', $value ) > strlen( $value ) / 15; // 常常斷開的比較像一般單字
		return $turns / $pairs >= ( $words ? 0.5 : 0.35 );
	}

	/**
	 * 文字裡的密碼、Email、網址帶的帳密與權杖、認得出來的金鑰、卡號。
	 * people＝none 時 Email 留著（網站自己的聯絡信箱）；customer 時連電話一起遮。
	 */
	private static function scrub( string $text, string $people ): string {
		if ( '' === $text ) {
			return '';
		}
		$text = YSHistorySecretText::hide( $text );
		$text = (string) preg_replace( self::SECRET_VALUE, '***', $text );
		$text = (string) preg_replace( '#(\b[a-z][a-z0-9+.-]*://)[^/\s:@"\'<>]+:[^/\s@"\'<>]+@#i', '$1', $text );
		$text = (string) preg_replace_callback(
			'/([?&])([^=&#\s"\'<>]{1,60})=([^&#\s"\'<>]*)/',
			static function ( array $m ): string {
				return '' !== $m[3] && ( self::is_secret_name( $m[2] ) || 'code' === strtolower( $m[2] ) ) ? $m[1] . $m[2] . '=***' : $m[0];
			},
			$text
		);
		if ( 'none' !== $people && str_contains( $text, '@' ) ) {
			$text = (string) preg_replace_callback(
				'/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/',
				static function ( array $m ): string {
					return self::email( $m[0] );
				},
				$text
			);
		}
		if ( 'customer' === $people ) {
			// 台灣的手機，以及區碼後面有分隔的市話。
			$text = (string) preg_replace( '/(?<![\d.-])(?:(?:\+?886[ -]?|0)9\d{2}[ -]?\d{3}[ -]?\d{3}|(?:\+?886[ -]?|0)\d{1,2}[ -]\d{3,4}[ -]?\d{4})(?![\d-])/', '***', $text );
		}
		// 卡號：中間可以有空格或連字號，長度與開頭要是真的發卡組織，檢查碼也要對。商品條碼（471 開頭 13 碼）不會中。
		return (string) preg_replace_callback(
			'/(?<!\d)(?<!\d\.)\d(?:[ -]?\d){13,18}(?!\d|\.\d)/',
			static function ( array $m ): string {
				return self::hide_card( $m[0] );
			},
			$text
		);
	}

	/** 一串數字（可能用空格或連字號分段）裡的卡號只留末四碼。卡號後面常常跟著到期日或安全碼，所以逐段組合著看。 */
	private static function hide_card( string $text ): string {
		$parts = preg_split( '/([ -])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$parts = is_array( $parts ) ? $parts : [ $text ];
		$count = count( $parts );
		for ( $from = 0; $from < $count; $from += 2 ) {
			$digits = '';
			for ( $to = $from; $to < $count; $to += 2 ) {
				$digits .= $parts[ $to ];
				if ( self::is_card_number( $digits ) ) {
					return implode( '', array_slice( $parts, 0, $from ) ) . '****' . substr( $digits, -4 ) . ( $to + 1 < $count ? ' ***' : '' );
				}
			}
		}
		return $text;
	}

	/** Visa、萬事達（含 2 開頭）、美國運通、大來、JCB、Discover、銀聯。 */
	private static function is_card_number( string $digits ): bool {
		if ( 1 !== preg_match( '/^(4\d{15}|4\d{18}|5[1-5]\d{14}|2(2[2-9]|[3-6]\d|7[01])\d{13}|2720\d{12}|3[47]\d{13}|3(0[0-5]|[689]\d)\d{11}|35\d{14}|6(011|4[4-9]\d|5\d\d)\d{12}|62\d{14,17})$/D', $digits ) ) {
			return false;
		}
		$sum = 0;
		foreach ( array_reverse( str_split( $digits ) ) as $i => $digit ) {
			$n    = (int) $digit * ( $i % 2 ? 2 : 1 );
			$sum += $n > 9 ? $n - 9 : $n;
		}
		return 0 === $sum % 10;
	}

	/**
	 * 換成可以存進 JSON 的值：是非與 null 照原樣，數字與文字遮過再截短；陣列與物件轉成一行文字，裡面的秘密先拿掉。
	 *
	 * @param mixed $value
	 * @return bool|float|int|string|null
	 */
	private static function value( $value, int $max, string $people ) {
		self::$total = 0;
		$value       = self::tidy( $value, 0, $max, $people );
		if ( is_array( $value ) ) {
			$json  = wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$value = self::short( is_string( $json ) ? $json : '', $max );
		}
		return $value;
	}

	/**
	 * @param mixed $value
	 * @return array<mixed>|bool|float|int|string|null
	 */
	private static function tidy( $value, int $depth, int $max, string $people ) {
		if ( null === $value || is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			$text = is_int( $value ) ? (string) $value : ( is_finite( $value ) ? sprintf( '%.0F', $value ) : '' );
			if ( strlen( $text ) >= 14 && self::is_card_number( $text ) ) {
				return '****' . substr( $text, -4 );
			}
			return '' === $text ? (string) $value : $value;
		}
		if ( is_string( $value ) ) {
			// 先切到夠用的長度再遮（全文可能有好幾 MB）；多留一些，讓切斷的那一小段不會出現在存下來的內容裡。
			return self::short( self::scrub( YSHistoryContext::cut( $value, 2 * $max + 200 ), $people ), $max );
		}
		if ( $value instanceof \DateTimeInterface ) {
			return $value->format( 'Y-m-d H:i:s' );
		}
		if ( ! is_array( $value ) && ! is_object( $value ) ) {
			return '';
		}
		if ( $depth >= self::DEPTH_MAX ) {
			return '…';
		}
		if ( is_object( $value ) ) {
			$value = $value instanceof \JsonSerializable ? $value->jsonSerialize() : get_object_vars( $value );
			if ( ! is_array( $value ) ) {
				return self::tidy( $value, $depth + 1, $max, $people );
			}
		}
		$out = [];
		foreach ( array_slice( $value, 0, self::ITEMS_MAX, true ) as $key => $item ) {
			if ( ++self::$total > self::TOTAL_MAX ) {
				break;
			}
			// 欄位名稱是秘密或個人資料時整個不留，下面還有好幾層也一樣（api_keys 底下常常只有編號）。
			$hide        = self::looks_secret( $item ) || ( is_string( $key ) && self::hides( $key, $item, $people ) );
			$out[ $key ] = $hide ? '***' : self::tidy( $item, $depth + 1, $max, $people );
		}
		if ( count( $value ) > count( $out ) ) {
			$out['…'] = count( $value ) - count( $out );
		}
		return $out;
	}

	private static function short( string $value, int $max ): string {
		$short = YSHistoryContext::cut( $value, $max );
		return $short === $value ? $value : $short . '…';
	}

	/** 沒有標籤、沒有換行的一行文字。 @param mixed $text */
	private static function plain( $text, int $max ): string {
		return is_scalar( $text )
			? trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( YSHistoryContext::cut( (string) $text, 20 * $max ) ) ) )
			: '';
	}

	/** @param mixed $field */
	private static function field_name( $field ): string {
		return is_string( $field ) || is_int( $field ) ? YSHistoryContext::cut( trim( (string) $field ), 100 ) : '';
	}

	/** HashIV、apiKey、billing.first_name → hash_iv、api_key、billing_first_name。 */
	private static function snake( string $name ): string {
		$name = (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $name );
		$name = (string) preg_replace( '/([A-Z]+)([A-Z][a-z])/', '$1_$2', $name );
		return trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $name ) ), '_' );
	}
}
