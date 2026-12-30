<?php
/**
 * 操作歷史：夾在一段文字裡的密碼與金鑰（v1.13.0）。
 *
 * 欄位名稱看得出來的由 YSHistoryMask 處理。這裡處理的是名稱與值寫在同一段文字裡的：JSON、序列化、XML、設定檔（password=…）、
 * 「密碼：…」，以及網址本身就是鑰匙的通知網址（Teams、Slack、Zapier、Google Apps Script）。只遮那個值，旁邊的字留著。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

defined( 'ABSPATH' ) || exit;

final class YSHistorySecretText {

	/** Pass、PW 也是票券與寬度的意思（JR Pass：2,500 元、PW：30cm）：後面要像密碼才算，英文數字都有、六個字以上，不是金額、時間、網址。 */
	private const LIKE_PASSWORD = '(?=\s{0,3}[:：]\s{0,3}(?!https?://|[A-Za-z]{0,3}\$|\d{1,2}:\d\d)(?=[\x21-\x7E]{0,60}\d)(?=[\x21-\x7E]{0,60}[A-Za-z])[\x21-\x7E]{6})';

	/** 後面是冒號時，名稱要是這些才算：一般句子也常用冒號（Key：C 大調）。db_pass 這種不用看後面。 */
	private const NAMES = '(?<=[_.])(?:pass|pw)|(?:pass|pw)' . self::LIKE_PASSWORD . '|passw(?:or)?ds?|pass[ _-]?phrase|pass[ _-]?code|pwd|secret|token|credentials?|authorization|(?:api|access|private|secret|hash|license|merchant|encryption)[ _-]?key|hash[ _-]?iv';

	private const NAMES_ZH = '密碼|金鑰|密鑰|私鑰|權杖|驗證碼|安全碼|備援碼|密語|通關碼|通行碼|口令|授權碼|交易碼|檢查碼|PIN\s?碼';

	/** 名稱跟後面的分隔；第一組是名稱。 */
	private const NAMED = '~(?|'
		. '(?<=["\'])([A-Za-z_][\w.:-]{0,80})\\\\{0,8}["\']\s{0,5}(?::|=>)\s{0,5}' // "password": 'password' =>
		. '|(?<=")([A-Za-z_][\w.:-]{0,80})";(?=[abdisO]:)' // 序列化
		. '|<(?:[\w-]{1,40}:)?([A-Za-z_][\w.-]{0,80})(?:\s[^<>]{0,200})?>' // <password>
		. '|\bdefine\s{0,3}\(\s{0,3}["\']([A-Za-z_]\w{0,80})["\']\s{0,3},\s{0,3}' // define( 'DB_PASSWORD',
		. '|(?<![A-Za-z0-9_])([A-Za-z_][\w.-]{0,80})\s{0,3}(?:=(?![=>])|＝)\s{0,3}' // password=。前面緊接著中文也算
		. '|(?<![A-Za-z0-9_])((?:[A-Za-z0-9_.-]{0,40}[_.-])?(?:' . self::NAMES . '))\s{0,3}[:：]\s{0,3}' // password:
		. ')~iu';

	/** 值的寫法，照順序試：第一組是開頭，第二組是值，第三組是結尾。被截斷的算到最後面。 */
	private const VALUES = [
		'~(s:\d{1,9}:")(.*?)("(?=;(?:[abdisO]:|N;|\}|\z)|\z)|\z)~Aus', // 序列化的文字
		'~([bdi]:)([^;]{1,60})()~Au', // 序列化的數字
		'~((?:a:\d{1,9}|O:\d{1,9}:"[^"]{0,200}":\d{1,9}):)(\{(?:[^{}]++|(?2))*+(?:\}|\z))()~Au', // 序列化的陣列
		'~(\\\\{0,8}["\'])(.*?)((?<!\\\\)\1|\z)~Aus', // 引號裡的，中間可以有跳脫的引號
		'~()(\{(?:[^{}]++|(?2))*+(?:\}|\z))()~Au',
		'~()(\[(?:[^\[\]]++|(?2))*+(?:\]|\z))()~Au',
		'~((?:Bearer|Basic|Digest)\s{1,3})([^\s"\'<>,;]+)()~Aiu',
		'~()([^\s"\'<>&,;，。；、）」』】]+)()~Au',
	];

	/** <password> 後面的。 */
	private const VALUES_XML = [
		'~(<!\[CDATA\[)(.*?)(\]\]>|\z)~Aus',
		'~()([^<]+)()~Au',
	];

	/** 「密碼：abc」「密碼是 abc」「密碼改成：abc」「密碼「abc」」。值只認英數與符號：後面接中文的是說明，不是密碼。 */
	private const CHINESE = '#((?:' . self::NAMES_ZH . ')\s{0,3}(?:(?:[:：=＝]|已?(?:重設|重置|更新|更改|變更|修改|設定|改|換|設)?[是為成]\s{0,3}[:：=＝]?)(?:\s|&nbsp;|<[^<>]{0,100}>|[「『“"\'【(（]){0,5}|[「『“"\'【(（]\s{0,3}))(?!https?://)(?:(?![<>"\'])[!-~]){3,200}#u';

	/** 「密碼 abc12345」「密碼 - abc12345」：值要英文數字都有。 */
	private const CHINESE_SPACE = '#((?:' . self::NAMES_ZH . ')(?:\s{1,3}[-–—→]\s|\s|&nbsp;|<[^<>]{0,100}>){1,5})(?!https?://)(?=[!-~]{0,60}\d)(?=[!-~]{0,60}[A-Za-z])(?:(?![<>"\'])[!-~]){6,200}#u';

	/** The password is abc123. */
	private const ENGLISH = '#(\b(?:passw(?:or)?d|pass ?code|pwd|pin)\s{1,3}(?:is|was|(?:changed|set|reset|updated) to)\s{1,3})(?=[!-~]{0,60}\d)(?:(?![<>"\'])[!-~]){3,200}#iu';

	/** 拿到網址就能用的通知網址：留到看得出是哪一家為止。 */
	private const HOOKS = '~(\bhttps?://(?:(?:[^\s/"\'<>]{0,100}\.)?(?:web)?hooks?\.[^\s/"\'<>]{1,100}/|script\.google\.com/macros/s/|maker\.ifttt\.com/|[^\s"\'<>]{1,200}?/(?:web)?hooks?/(?=[^\s"\'<>]{0,200}\d|[^\s"\'<>]{16})))[^\s"\'<>]+~iu';

	/** 遮過的文字。處理不了的回空字串：寧可不存，也不要把密碼存進去。 */
	public static function hide( string $text ): string {
		if ( strlen( $text ) < 5 ) {
			return $text;
		}
		if ( false !== stripos( $text, 'http' ) ) {
			$text = (string) preg_replace( self::HOOKS, '$1***', $text );
		}
		$text = self::hide_named( $text );
		if ( 1 === preg_match( '/' . self::NAMES_ZH . '/u', $text ) ) {
			$text = (string) preg_replace( [ self::CHINESE, self::CHINESE_SPACE ], '$1***', $text );
		}
		return (string) preg_replace( self::ENGLISH, '$1***', $text );
	}

	/** 名稱是秘密的，後面那個值換成 ***。 */
	private static function hide_named( string $text ): string {
		$out = '';
		$at  = 0;
		while ( 1 === ( $hit = preg_match( self::NAMED, $text, $m, PREG_OFFSET_CAPTURE, $at ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition, Squiz.PHP.DisallowMultipleAssignments
			[ $name, $start ] = $m[1];
			$secret           = YSHistoryMask::is_secret_name( $name );
			// 不是秘密的只跳過名稱：後面的值裡面可能還有別的名稱。
			$end  = $secret ? $m[0][1] + strlen( $m[0][0] ) : $start + strlen( $name );
			$out .= substr( $text, $at, $end - $at );
			$at   = $end;
			if ( ! $secret ) {
				continue;
			}
			[ $length, $hidden ] = self::value_at( $text, $at, '<' === $m[0][0][0] ? self::VALUES_XML : self::VALUES );
			if ( $length < 0 ) {
				return '';
			}
			$out .= $hidden;
			$at  += $length;
		}
		return false === $hit ? '' : $out . substr( $text, $at );
	}

	/**
	 * 這個位置的值有多長、換成什麼。
	 *
	 * @param string[] $patterns
	 * @return array{0:int,1:string} 長度 -1＝處理不了。
	 */
	private static function value_at( string $text, int $at, array $patterns ): array {
		foreach ( $patterns as $pattern ) {
			$hit = preg_match( $pattern, $text, $m, 0, $at );
			if ( false === $hit ) {
				return [ -1, '' ];
			}
			if ( 1 === $hit ) {
				$plain = in_array( strtolower( trim( $m[2] ) ), [ '', '0', '1', 'yes', 'no', 'on', 'off', 'true', 'false', 'null' ], true ); // 只是開關的看得到比較有用
				return [ strlen( $m[0] ), $plain ? $m[0] : $m[1] . '***' . $m[3] ];
			}
		}
		return [ 0, '' ];
	}
}
