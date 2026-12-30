<?php
/**
 * WordPress 來源的文字（v1.13.0）：動作分組、一句話說明、欄位名稱、對象的後台網址。
 *
 * 不逐列查資料庫：prime() 先把這一頁的對象一次載入，describe() 只看快取，沒有就不給連結（對象可能已經刪了）。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

defined( 'ABSPATH' ) || exit;

final class YSWordPressText {

	/** @return array<string,array{0:string,1:string[]}> */
	public static function groups(): array {
		return [
			'posts'      => [ __( '文章與頁面', 'ys-admin-menu' ), [ 'post_created', 'post_published', 'post_updated', 'post_trashed', 'post_restored', 'post_deleted' ] ],
			'media'      => [ __( '媒體', 'ys-admin-menu' ), [ 'media_added', 'media_updated', 'media_trashed', 'media_restored', 'media_deleted' ] ],
			'terms'      => [ __( '分類與標籤', 'ys-admin-menu' ), [ 'term_created', 'term_updated', 'term_deleted' ] ],
			'comments'   => [ __( '留言', 'ys-admin-menu' ), [ 'comment_approved', 'comment_unapproved', 'comment_spammed', 'comment_trashed', 'comment_restored', 'comment_deleted', 'comment_spam_deleted', 'comment_updated', 'comment_replied' ] ],
			'users'      => [ __( '使用者與角色', 'ys-admin-menu' ), [ 'user_created', 'user_registered', 'user_updated', 'user_role_changed', 'user_deleted', 'user_removed', 'roles_changed' ] ],
			'plugins'    => [ __( '外掛', 'ys-admin-menu' ), [ 'plugin_installed', 'plugin_activated', 'plugin_deactivated', 'plugin_updated', 'plugin_deleted', 'plugin_install_failed', 'plugin_update_failed', 'plugin_auto_update_on', 'plugin_auto_update_off' ] ],
			'appearance' => [ __( '佈景與外觀', 'ys-admin-menu' ), [ 'theme_installed', 'theme_switched', 'theme_updated', 'theme_deleted', 'theme_install_failed', 'theme_update_failed', 'theme_auto_update_on', 'theme_auto_update_off', 'theme_mods_updated', 'menu_created', 'menu_updated', 'menu_deleted', 'menu_locations_updated', 'widgets_updated' ] ],
			'files'      => [ __( '檔案編輯', 'ys-admin-menu' ), [ 'file_edited' ] ],
			'settings'   => [ __( '網站設定', 'ys-admin-menu' ), [ 'settings_updated' ] ],
			'core'       => [ __( 'WordPress 更新', 'ys-admin-menu' ), [ 'core_updated', 'core_update_failed' ] ],
			'tools'      => [ __( '匯出、匯入與個人資料', 'ys-admin-menu' ), [ 'content_exported', 'content_imported', 'privacy_requested', 'privacy_confirmed', 'privacy_exported', 'privacy_erased' ] ],
		];
	}

	/** 這一頁要顯示的對象一次載入。 @param array<int,array<string,mixed>> $rows */
	public static function prime( array $rows ): void {
		$ids = [ 'post' => [], 'user' => [], 'term' => [], 'comment' => [] ];
		foreach ( $rows as $row ) {
			$id   = (int) ( $row['object_id'] ?? 0 );
			$type = (string) ( $row['object_type'] ?? '' );
			if ( $id > 0 && in_array( $row['source'] ?? '', [ 'wordpress', 'security' ], true ) ) {
				$kind = in_array( $type, [ 'user', 'term', 'comment' ], true ) ? $type : ( post_type_exists( $type ) ? 'post' : '' );
				if ( '' !== $kind ) {
					$ids[ $kind ][ $id ] = $id;
				}
			}
		}
		if ( [] !== $ids['post'] ) {
			_prime_post_caches( array_values( $ids['post'] ), false, false );
		}
		if ( [] !== $ids['user'] ) {
			cache_users( array_values( $ids['user'] ) );
		}
		if ( [] !== $ids['term'] ) {
			_prime_term_caches( array_values( $ids['term'] ), false );
		}
		if ( [] !== $ids['comment'] ) {
			_prime_comment_caches( array_values( $ids['comment'] ), false );
		}
	}

	/** @param array<string,mixed> $row @return null|array{text:string,url?:string,fields?:array<string,string>} */
	public static function describe( array $row ): ?array {
		$labels = self::labels( $row );
		$text   = self::text( $row, $labels );
		if ( null === $text ) {
			return null;
		}
		$out = [ 'text' => $text ];
		$url = self::url( $row );
		if ( '' !== $url ) {
			$out['url'] = $url;
		}
		$fields = YSSentence::used( $row, $labels );
		if ( [] !== $fields ) {
			$out['fields'] = $fields;
		}
		return $out;
	}

	/** @param array<string,mixed> $row @param array<string,string> $labels */
	private static function text( array $row, array $labels ): ?string {
		$event = (string) ( $row['event'] ?? '' );
		$name  = YSSentence::object( $row );
		if ( str_starts_with( $event, 'post_' ) ) {
			$type = (string) ( $row['object_type'] ?? '' );
			$name = in_array( $type, [ 'wp_global_styles', 'custom_css' ], true ) ? '' : $name; // 一個佈景只有一份，不用寫編號
			return self::post_text( $row, $event, self::type_name( $type ) . $name, $labels );
		}
		if ( str_starts_with( $event, 'term_' ) ) {
			$taxonomy = get_taxonomy( (string) YSSentence::arg( $row, 'taxonomy' ) );
			$what     = ( $taxonomy ? (string) $taxonomy->labels->singular_name : __( '分類', 'ys-admin-menu' ) ) . $name;
			switch ( $event ) {
				case 'term_created':
					return __( '新增', 'ys-admin-menu' ) . $what;
				case 'term_updated':
					return YSSentence::edited( $what, $row, $labels );
				case 'term_deleted':
					$posts = (int) YSSentence::arg( $row, 'posts', 0 );
					/* translators: 1: term, 2: number of posts */
					return $posts > 0 ? sprintf( __( '刪除%1$s（原本有 %2$d 篇在用）', 'ys-admin-menu' ), $what, $posts ) : __( '刪除', 'ys-admin-menu' ) . $what;
			}
			return null;
		}
		if ( str_starts_with( $event, 'comment_' ) ) {
			return self::comment_text( $row, $event, $labels );
		}
		if ( str_starts_with( $event, 'user_' ) || 'roles_changed' === $event ) {
			return self::user_text( $row, $event, $name, $labels );
		}
		$version = self::version( $row );
		$why     = (string) YSSentence::arg( $row, 'why' );
		$why     = '' === $why ? '' : '：' . $why;
		$auto    = __( '（檔案不見了，由 WordPress 自動停用）', 'ys-admin-menu' );
		switch ( $event ) {
			case 'media_added':
				return __( '上傳', 'ys-admin-menu' ) . $name;
			case 'media_updated':
				return YSSentence::edited( __( '媒體', 'ys-admin-menu' ) . $name, $row, $labels );
			case 'media_trashed':
				/* translators: %s: file */
				return sprintf( __( '把媒體%s移到回收桶', 'ys-admin-menu' ), $name );
			case 'media_restored':
				return __( '從回收桶還原媒體', 'ys-admin-menu' ) . $name;
			case 'media_deleted':
				return __( '刪除媒體', 'ys-admin-menu' ) . $name;

			case 'plugin_installed':
				return __( '安裝外掛', 'ys-admin-menu' ) . $name . $version;
			case 'plugin_activated':
				return __( '啟用外掛', 'ys-admin-menu' ) . $name;
			case 'plugin_deactivated':
				return __( '停用外掛', 'ys-admin-menu' ) . $name . ( YSSentence::arg( $row, 'missing' ) ? $auto : '' );
			case 'plugin_updated':
				return __( '更新外掛', 'ys-admin-menu' ) . $name . $version;
			case 'plugin_deleted':
				return __( '刪除外掛', 'ys-admin-menu' ) . $name;
			case 'plugin_install_failed':
				return __( '安裝外掛失敗', 'ys-admin-menu' ) . $name . $why;
			case 'plugin_update_failed':
				return __( '更新外掛失敗', 'ys-admin-menu' ) . $name . $why;
			case 'plugin_auto_update_on':
				/* translators: %s: plugin */
				return sprintf( __( '開啟外掛%s的自動更新', 'ys-admin-menu' ), $name );
			case 'plugin_auto_update_off':
				/* translators: %s: plugin */
				return sprintf( __( '關閉外掛%s的自動更新', 'ys-admin-menu' ), $name );

			case 'theme_installed':
				return __( '安裝佈景', 'ys-admin-menu' ) . $name . $version;
			case 'theme_switched':
				/* translators: %s: theme */
				return sprintf( __( '換成佈景%s', 'ys-admin-menu' ), $name );
			case 'theme_updated':
				return __( '更新佈景', 'ys-admin-menu' ) . $name . $version;
			case 'theme_deleted':
				return __( '刪除佈景', 'ys-admin-menu' ) . $name;
			case 'theme_install_failed':
				return __( '安裝佈景失敗', 'ys-admin-menu' ) . $name . $why;
			case 'theme_update_failed':
				return __( '更新佈景失敗', 'ys-admin-menu' ) . $name . $why;
			case 'theme_auto_update_on':
				/* translators: %s: theme */
				return sprintf( __( '開啟佈景%s的自動更新', 'ys-admin-menu' ), $name );
			case 'theme_auto_update_off':
				/* translators: %s: theme */
				return sprintf( __( '關閉佈景%s的自動更新', 'ys-admin-menu' ), $name );
			case 'theme_mods_updated':
				return YSSentence::edited( __( '佈景外觀', 'ys-admin-menu' ) . $name, $row, $labels );

			case 'menu_created':
				return __( '新增選單', 'ys-admin-menu' ) . $name;
			case 'menu_updated':
				return YSSentence::edited( __( '選單', 'ys-admin-menu' ) . $name, $row, $labels );
			case 'menu_deleted':
				return __( '刪除選單', 'ys-admin-menu' ) . $name;
			case 'menu_locations_updated':
				return YSSentence::edited( __( '選單顯示位置', 'ys-admin-menu' ), $row, $labels );
			case 'widgets_updated':
				return YSSentence::edited( __( '小工具', 'ys-admin-menu' ), $row, $labels );

			case 'file_edited':
				$from = (int) YSSentence::arg( $row, 'from', 0 );
				$to   = (int) YSSentence::arg( $row, 'to', 0 );
				$rows = $from === $to
					/* translators: %d: number of lines */
					? sprintf( __( '（行數不變，%d 行）', 'ys-admin-menu' ), $to )
					/* translators: 1: old number of lines, 2: new number of lines */
					: sprintf( __( '（%1$d 行 → %2$d 行）', 'ys-admin-menu' ), $from, $to );
				/* translators: 1: plugin or theme, 2: file name */
				return sprintf( __( '用檔案編輯器改了%1$s的檔案 %2$s', 'ys-admin-menu' ), $name, (string) YSSentence::arg( $row, 'file' ) ) . $rows;

			case 'settings_updated':
				return YSSentence::edited( self::page_name( (string) ( $row['object_id'] ?? '' ) ), $row, $labels );

			case 'core_updated':
				return __( '更新 WordPress', 'ys-admin-menu' ) . $version;
			case 'core_update_failed':
				return __( '更新 WordPress 失敗', 'ys-admin-menu' ) . $why;

			case 'content_exported':
				$what = (string) YSSentence::arg( $row, 'content' );
				return '' === $what ? __( '匯出全部內容', 'ys-admin-menu' ) : __( '匯出內容：', 'ys-admin-menu' ) . $what;
			case 'content_imported':
				/* translators: %d: number of items */
				$text = sprintf( __( '匯入內容，共 %d 筆', 'ys-admin-menu' ), (int) YSSentence::arg( $row, 'items', 0 ) );
				return YSSentence::arg( $row, 'finished', true ) ? $text : $text . __( '（中途停止，沒有匯入完）', 'ys-admin-menu' );
			case 'privacy_requested':
			case 'privacy_confirmed':
				$kind = 'erase' === YSSentence::arg( $row, 'kind' ) ? __( '刪除個人資料', 'ys-admin-menu' ) : __( '匯出個人資料', 'ys-admin-menu' );
				$verb = 'privacy_requested' === $event ? __( '建立', 'ys-admin-menu' ) : __( '本人確認了', 'ys-admin-menu' );
				return $verb . $kind . __( '的請求', 'ys-admin-menu' ) . '（#' . (int) ( $row['object_id'] ?? 0 ) . '）';
			case 'privacy_exported':
				return __( '匯出個人資料', 'ys-admin-menu' ) . '（#' . (int) ( $row['object_id'] ?? 0 ) . '）';
			case 'privacy_erased':
				return __( '刪除個人資料', 'ys-admin-menu' ) . '（#' . (int) ( $row['object_id'] ?? 0 ) . '）';
		}
		return null;
	}

	/** @param array<string,mixed> $row @param array<string,string> $labels */
	private static function post_text( array $row, string $event, string $what, array $labels ): ?string {
		switch ( $event ) {
			case 'post_created':
				return __( '新增', 'ys-admin-menu' ) . $what;
			case 'post_published':
				return __( '發佈', 'ys-admin-menu' ) . $what;
			case 'post_updated':
				$revision = (string) YSSentence::arg( $row, 'revision' );
				if ( '' !== $revision ) {
					/* translators: 1: post, 2: date */
					return sprintf( __( '把%1$s還原成 %2$s 的版本', 'ys-admin-menu' ), $what, $revision );
				}
				return YSSentence::edited( $what, $row, $labels );
			case 'post_trashed':
				/* translators: %s: post */
				return sprintf( __( '把%s移到回收桶', 'ys-admin-menu' ), $what );
			case 'post_restored':
				return __( '從回收桶還原', 'ys-admin-menu' ) . $what;
			case 'post_deleted':
				return __( '永久刪除', 'ys-admin-menu' ) . $what;
		}
		return null;
	}

	/** @param array<string,mixed> $row @param array<string,string> $labels */
	private static function comment_text( array $row, string $event, array $labels ): ?string {
		$on   = trim( (string) ( $row['object_label'] ?? '' ) );
		$id   = (string) ( $row['object_id'] ?? '' );
		$what = ( '' === $on ? '' : '「' . $on . '」的' ) . __( '留言', 'ys-admin-menu' ) . ( '' === $id ? '' : '（#' . $id . '）' );
		switch ( $event ) {
			case 'comment_approved':
				return __( '核准', 'ys-admin-menu' ) . $what;
			case 'comment_unapproved':
				/* translators: %s: comment */
				return sprintf( __( '把%s改成待審', 'ys-admin-menu' ), $what );
			case 'comment_spammed':
				/* translators: %s: comment */
				return sprintf( __( '把%s標成垃圾留言', 'ys-admin-menu' ), $what );
			case 'comment_trashed':
				/* translators: %s: comment */
				return sprintf( __( '把%s移到回收桶', 'ys-admin-menu' ), $what );
			case 'comment_restored':
				return __( '還原', 'ys-admin-menu' ) . $what;
			case 'comment_deleted':
				return __( '永久刪除', 'ys-admin-menu' ) . $what;
			case 'comment_spam_deleted':
				return __( '永久刪除垃圾留言', 'ys-admin-menu' );
			case 'comment_updated':
				return YSSentence::edited( $what, $row, $labels );
			case 'comment_replied':
				$verb = YSSentence::arg( $row, 'approved' ) ? __( '核准並回覆', 'ys-admin-menu' ) : __( '回覆', 'ys-admin-menu' );
				return $verb . ( '' === $on ? '' : '「' . $on . '」的' ) . __( '留言', 'ys-admin-menu' );
		}
		return null;
	}

	/** @param array<string,mixed> $row @param array<string,string> $labels */
	private static function user_text( array $row, string $event, string $name, array $labels ): ?string {
		$role = (string) ( $row['data']['changes']['role'][1] ?? YSSentence::arg( $row, 'role' ) );
		switch ( $event ) {
			case 'user_created':
				return __( '新增使用者', 'ys-admin-menu' ) . $name . ( '' === $role ? '' : '（' . $role . '）' );
			case 'user_registered':
				return __( '有人註冊成為會員', 'ys-admin-menu' );
			case 'user_updated':
				if ( [ 'user_pass' ] === YSSentence::keys( $row ) ) {
					/* translators: %s: user */
					return sprintf( __( '改了使用者%s的密碼', 'ys-admin-menu' ), $name );
				}
				return YSSentence::edited( __( '使用者', 'ys-admin-menu' ) . $name, $row, $labels );
			case 'user_role_changed':
				$changes = (array) ( $row['data']['changes'] ?? [] );
				$rest    = array_diff( YSSentence::keys( $row ), [ 'role', 'extra_caps', 'super_admin' ] );
				$tail    = [] === $rest ? '' : __( '，同時改了其他資料', 'ys-admin-menu' );
				if ( isset( $changes['role'] ) ) {
					/* translators: 1: user, 2: old role, 3: new role */
					return sprintf( __( '把使用者%1$s從 %2$s 改成 %3$s', 'ys-admin-menu' ), $name, (string) $changes['role'][0], (string) $changes['role'][1] ) . $tail;
				}
				if ( isset( $changes['super_admin'] ) ) {
					/* translators: %s: user */
					return sprintf( 'warning' === ( $row['level'] ?? '' ) ? __( '把使用者%s設成整個網路的管理員', 'ys-admin-menu' ) : __( '取消使用者%s的整個網路管理員身分', 'ys-admin-menu' ), $name );
				}
				/* translators: %s: user */
				return sprintf( __( '改了使用者%s的個別權限', 'ys-admin-menu' ), $name ) . $tail;
			case 'user_deleted':
				$heir = (string) YSSentence::arg( $row, 'reassign' );
				/* translators: %s: user */
				return __( '刪除使用者', 'ys-admin-menu' ) . $name . ( '' === $heir ? '' : sprintf( __( '，內容轉給「%s」', 'ys-admin-menu' ), $heir ) );
			case 'user_removed':
				/* translators: %s: user */
				return sprintf( __( '把使用者%s移出這個網站', 'ys-admin-menu' ), $name );
			case 'roles_changed':
				$changes = (array) ( $row['data']['changes'] ?? [] );
				if ( 1 !== count( $changes ) ) {
					return YSSentence::edited( __( '角色的權限', 'ys-admin-menu' ), $row, $labels );
				}
				$key   = (string) array_key_first( $changes );
				$parts = [];
				foreach ( [ 1 => __( '增加', 'ys-admin-menu' ), 0 => __( '減少', 'ys-admin-menu' ) ] as $i => $word ) {
					$caps = is_string( $changes[ $key ][ $i ] ?? null ) ? $changes[ $key ][ $i ] : '';
					if ( '' !== $caps ) {
						$parts[] = $word . ( strlen( $caps ) > 120 ? __( '了很多項', 'ys-admin-menu' ) : ' ' . $caps );
					}
				}
				/* translators: 1: role, 2: changes */
				return sprintf( __( '修改角色「%1$s」的權限：%2$s', 'ys-admin-menu' ), $labels[ $key ] ?? $key, implode( '，', $parts ) );
		}
		return null;
	}

	/** @param array<string,mixed> $row */
	private static function version( array $row ): string {
		$from = (string) YSSentence::arg( $row, 'from' );
		$to   = (string) YSSentence::arg( $row, 'to' );
		if ( '' === $to ) {
			return '';
		}
		if ( '' === $from ) {
			return '（' . $to . '）';
		}
		/* translators: %s: version */
		return $from === $to ? sprintf( __( '（重新安裝 %s）', 'ys-admin-menu' ), $to ) : '（' . $from . ' → ' . $to . '）';
	}

	private static function type_name( string $type ): string {
		$own = [
			'wp_global_styles' => __( '全站樣式', 'ys-admin-menu' ),
			'custom_css'       => __( '附加的 CSS', 'ys-admin-menu' ),
		];
		$object = isset( $own[ $type ] ) ? null : get_post_type_object( $type );
		return $own[ $type ] ?? ( $object ? (string) $object->labels->singular_name : __( '內容', 'ys-admin-menu' ) );
	}

	private static function page_name( string $page ): string {
		$pages = [
			'general'    => __( '一般設定', 'ys-admin-menu' ),
			'writing'    => __( '寫作設定', 'ys-admin-menu' ),
			'reading'    => __( '閱讀設定', 'ys-admin-menu' ),
			'discussion' => __( '討論設定', 'ys-admin-menu' ),
			'media'      => __( '媒體設定', 'ys-admin-menu' ),
			'permalink'  => __( '固定網址設定', 'ys-admin-menu' ),
			'privacy'    => __( '隱私權設定', 'ys-admin-menu' ),
			'theme'      => __( '佈景設定', 'ys-admin-menu' ),
		];
		return $pages[ $page ] ?? __( '網站設定', 'ys-admin-menu' );
	}

	/* ---------- 對象的網址 ---------- */

	/** @param array<string,mixed> $row */
	private static function url( array $row ): string {
		$id   = (int) ( $row['object_id'] ?? 0 );
		$type = (string) ( $row['object_type'] ?? '' );
		switch ( $type ) {
			case 'user':
				return $id > 0 && wp_cache_get( $id, 'users' ) ? admin_url( 'user-edit.php?user_id=' . $id ) : '';
			case 'term':
				$taxonomy = (string) YSSentence::arg( $row, 'taxonomy' );
				return $id > 0 && taxonomy_exists( $taxonomy ) && wp_cache_get( $id, 'terms' ) ? add_query_arg( [ 'taxonomy' => $taxonomy, 'tag_ID' => $id ], admin_url( 'term.php' ) ) : '';
			case 'comment':
				return $id > 0 && wp_cache_get( $id, 'comment' ) ? admin_url( 'comment.php?action=editcomment&c=' . $id ) : '';
			case 'plugin':
				return admin_url( 'plugins.php' );
			case 'theme':
				return admin_url( 'themes.php' );
			case 'nav_menu':
				return 'menu_deleted' === ( $row['event'] ?? '' ) || $id < 1 ? admin_url( 'nav-menus.php' ) : admin_url( 'nav-menus.php?action=edit&menu=' . $id );
			case 'widgets':
				return admin_url( 'widgets.php' );
			case 'settings':
				$page = (string) ( $row['object_id'] ?? '' );
				$file = [ 'privacy' => 'options-privacy.php', 'theme' => 'themes.php' ][ $page ] ?? 'options-' . sanitize_key( $page ) . '.php';
				return admin_url( $file );
			case 'custom_css':
				return admin_url( 'customize.php?autofocus[section]=custom_css' );
			case 'wp_global_styles':
				return admin_url( 'site-editor.php' );
		}
		if ( $id < 1 || ! post_type_exists( $type ) || ! wp_cache_get( $id, 'posts' ) ) {
			return '';
		}
		if ( 'trash' === get_post_status( $id ) ) {
			return admin_url( 'edit.php?post_status=trash&post_type=' . $type ); // 回收桶裡的不能編輯。
		}
		return (string) get_edit_post_link( $id, 'raw' );
	}

	/* ---------- 欄位名稱 ---------- */

	/** @param array<string,mixed> $row @return array<string,string> 欄位代碼 => 名稱（只有這一列用到的，加上固定的）。 */
	private static function labels( array $row ): array {
		$type   = (string) ( $row['object_type'] ?? '' );
		$labels = self::known( $type );
		foreach ( YSSentence::keys( $row ) as $key ) {
			if ( isset( $labels[ $key ] ) ) {
				continue;
			}
			if ( ! str_contains( $key, ':' ) ) {
				if ( str_starts_with( (string) ( $row['event'] ?? '' ), 'post_' ) ) {
					/* translators: %s: custom field name */
					$labels[ $key ] = sprintf( __( '自訂欄位 %s', 'ys-admin-menu' ), $key );
				}
				continue;
			}
			[ $kind, $name ] = explode( ':', $key, 2 );
			switch ( $kind ) {
				case 'tax':
					$taxonomy       = get_taxonomy( $name );
					$labels[ $key ] = $taxonomy ? (string) $taxonomy->labels->name : $name;
					break;
				case 'role':
					$labels[ $key ] = YSReadable::role( $name );
					break;
				case 'location':
					$labels[ $key ] = (string) ( get_registered_nav_menus()[ $name ] ?? $name );
					break;
				case 'sidebar':
					$labels[ $key ] = (string) ( $GLOBALS['wp_registered_sidebars'][ $name ]['name'] ?? $name );
					break;
				case 'widget':
					$labels[ $key ] = $name;
					break;
			}
		}
		return $labels;
	}

	/** @return array<string,string> */
	private static function known( string $type ): array {
		switch ( $type ) {
			case 'attachment':
				return [
					'post_title'   => __( '標題', 'ys-admin-menu' ),
					'post_excerpt' => __( '說明文字', 'ys-admin-menu' ),
					'post_content' => __( '內容說明', 'ys-admin-menu' ),
					'post_name'    => __( '網址代稱', 'ys-admin-menu' ),
					'post_parent'  => __( '附加到', 'ys-admin-menu' ),
					'alt'          => __( '替代文字', 'ys-admin-menu' ),
					'file'         => __( '檔案', 'ys-admin-menu' ),
				];
			case 'term':
				return [
					'name'         => __( '名稱', 'ys-admin-menu' ),
					'slug'         => __( '網址代稱', 'ys-admin-menu' ),
					'description'  => __( '說明', 'ys-admin-menu' ),
					'parent'       => __( '上層', 'ys-admin-menu' ),
					'thumbnail_id' => __( '圖片', 'ys-admin-menu' ),
				];
			case 'comment':
				return [
					'comment_content'      => __( '內容', 'ys-admin-menu' ),
					'comment_date'         => __( '日期', 'ys-admin-menu' ),
					'comment_approved'     => __( '狀態', 'ys-admin-menu' ),
					'comment_author'       => __( '留言者名稱', 'ys-admin-menu' ),
					'comment_author_email' => __( '留言者 Email', 'ys-admin-menu' ),
					'comment_author_url'   => __( '留言者網址', 'ys-admin-menu' ),
				];
			case 'user':
				return [
					'role'                 => __( '角色', 'ys-admin-menu' ),
					'extra_caps'           => __( '個別權限', 'ys-admin-menu' ),
					'super_admin'          => __( '整個網路的管理員', 'ys-admin-menu' ),
					'user_email'           => __( 'Email', 'ys-admin-menu' ),
					'user_pass'            => __( '密碼', 'ys-admin-menu' ),
					'user_login'           => __( '帳號', 'ys-admin-menu' ),
					'user_nicename'        => __( '網址代稱', 'ys-admin-menu' ),
					'user_url'             => __( '個人網站', 'ys-admin-menu' ),
					'display_name'         => __( '公開顯示的名稱', 'ys-admin-menu' ),
					'first_name'           => __( '名字', 'ys-admin-menu' ),
					'last_name'            => __( '姓氏', 'ys-admin-menu' ),
					'nickname'             => __( '暱稱', 'ys-admin-menu' ),
					'description'          => __( '自我介紹', 'ys-admin-menu' ),
					'locale'               => __( '語言', 'ys-admin-menu' ),
					'rich_editing'         => __( '視覺化編輯器', 'ys-admin-menu' ),
					'syntax_highlighting'  => __( '語法標示', 'ys-admin-menu' ),
					'comment_shortcuts'    => __( '留言快速鍵', 'ys-admin-menu' ),
					'admin_color'          => __( '後台配色', 'ys-admin-menu' ),
					'show_admin_bar_front' => __( '前台顯示工具列', 'ys-admin-menu' ),
				];
			case 'nav_menu':
				return [
					'menu_name'     => __( '選單名稱', 'ys-admin-menu' ),
					'items_added'   => __( '加入項目', 'ys-admin-menu' ),
					'items_removed' => __( '移除項目', 'ys-admin-menu' ),
					'items_renamed' => __( '項目名稱', 'ys-admin-menu' ),
					'items_url'     => __( '項目連結', 'ys-admin-menu' ),
					'items_order'   => __( '項目順序', 'ys-admin-menu' ),
				];
			case 'theme':
				return [
					'theme'            => __( '佈景', 'ys-admin-menu' ),
					'custom_logo'      => __( '網站標誌', 'ys-admin-menu' ),
					'background_color' => __( '背景色', 'ys-admin-menu' ),
					'background_image' => __( '背景圖', 'ys-admin-menu' ),
					'header_image'     => __( '頁首圖', 'ys-admin-menu' ),
				];
			case 'settings':
				return self::settings_names();
		}
		return [
			'post_title'        => __( '標題', 'ys-admin-menu' ),
			'post_content'      => 'wp_global_styles' === $type ? __( '樣式', 'ys-admin-menu' ) : __( '內文', 'ys-admin-menu' ),
			'post_excerpt'      => __( '摘要', 'ys-admin-menu' ),
			'post_status'       => __( '狀態', 'ys-admin-menu' ),
			'post_name'         => __( '網址代稱', 'ys-admin-menu' ),
			'post_author'       => __( '作者', 'ys-admin-menu' ),
			'post_parent'       => __( '上層頁面', 'ys-admin-menu' ),
			'post_date'         => __( '發佈日期', 'ys-admin-menu' ),
			'post_password'     => __( '內容密碼', 'ys-admin-menu' ),
			'post_type'         => __( '內容類型', 'ys-admin-menu' ),
			'menu_order'        => __( '順序', 'ys-admin-menu' ),
			'comment_status'    => __( '開放留言', 'ys-admin-menu' ),
			'ping_status'       => __( '引用通知', 'ys-admin-menu' ),
			'sticky'            => __( '置頂', 'ys-admin-menu' ),
			'_thumbnail_id'     => __( '精選圖片', 'ys-admin-menu' ),
			'_wp_page_template' => __( '頁面範本', 'ys-admin-menu' ),
			'footnotes'         => __( '註腳', 'ys-admin-menu' ),
			'_elementor_data'   => __( 'Elementor 內容', 'ys-admin-menu' ),
			'rank_math_title'   => __( 'SEO 標題', 'ys-admin-menu' ),
			'rank_math_description'     => __( 'SEO 描述', 'ys-admin-menu' ),
			'rank_math_focus_keyword'   => __( 'SEO 關鍵字', 'ys-admin-menu' ),
			'_yoast_wpseo_title'        => __( 'SEO 標題', 'ys-admin-menu' ),
			'_yoast_wpseo_metadesc'     => __( 'SEO 描述', 'ys-admin-menu' ),
			'_yoast_wpseo_focuskw'      => __( 'SEO 關鍵字', 'ys-admin-menu' ),
		];
	}

	/** @return array<string,string> */
	private static function settings_names(): array {
		return [
			'blogname'                      => __( '網站標題', 'ys-admin-menu' ),
			'blogdescription'               => __( '網站說明', 'ys-admin-menu' ),
			'site_icon'                     => __( '網站圖示', 'ys-admin-menu' ),
			'siteurl'                       => __( 'WordPress 網址', 'ys-admin-menu' ),
			'home'                          => __( '網站網址', 'ys-admin-menu' ),
			'admin_email'                   => __( '管理員 Email', 'ys-admin-menu' ),
			'new_admin_email'               => __( '新的管理員 Email（等信裡的連結確認）', 'ys-admin-menu' ),
			'users_can_register'            => __( '開放任何人註冊', 'ys-admin-menu' ),
			'default_role'                  => __( '新使用者的預設角色', 'ys-admin-menu' ),
			'WPLANG'                        => __( '網站語言', 'ys-admin-menu' ),
			'timezone_string'               => __( '時區', 'ys-admin-menu' ),
			'gmt_offset'                    => __( '時差', 'ys-admin-menu' ),
			'date_format'                   => __( '日期格式', 'ys-admin-menu' ),
			'time_format'                   => __( '時間格式', 'ys-admin-menu' ),
			'start_of_week'                 => __( '每週開始', 'ys-admin-menu' ),
			'default_category'              => __( '預設文章分類', 'ys-admin-menu' ),
			'default_post_format'           => __( '預設文章格式', 'ys-admin-menu' ),
			'default_email_category'        => __( 'Email 文章的預設分類', 'ys-admin-menu' ),
			'default_link_category'         => __( '預設連結分類', 'ys-admin-menu' ),
			'mailserver_url'                => __( '收信伺服器', 'ys-admin-menu' ),
			'mailserver_port'               => __( '收信伺服器連接埠', 'ys-admin-menu' ),
			'mailserver_login'              => __( '收信帳號', 'ys-admin-menu' ),
			'mailserver_pass'               => __( '收信密碼', 'ys-admin-menu' ),
			'ping_sites'                    => __( '更新通知服務', 'ys-admin-menu' ),
			'use_smilies'                   => __( '表情符號轉成圖片', 'ys-admin-menu' ),
			'use_balanceTags'               => __( '自動修正標籤', 'ys-admin-menu' ),
			'show_on_front'                 => __( '首頁顯示', 'ys-admin-menu' ),
			'page_on_front'                 => __( '首頁使用的頁面', 'ys-admin-menu' ),
			'page_for_posts'                => __( '文章列表頁', 'ys-admin-menu' ),
			'posts_per_page'                => __( '每頁文章數', 'ys-admin-menu' ),
			'posts_per_rss'                 => __( 'RSS 文章數', 'ys-admin-menu' ),
			'rss_use_excerpt'               => __( 'RSS 顯示', 'ys-admin-menu' ),
			'blog_public'                   => __( '允許搜尋引擎收錄', 'ys-admin-menu' ),
			'blog_charset'                  => __( '文字編碼', 'ys-admin-menu' ),
			'default_pingback_flag'         => __( '通知文章裡連到的網站', 'ys-admin-menu' ),
			'default_ping_status'           => __( '新文章接受引用通知', 'ys-admin-menu' ),
			'default_comment_status'        => __( '新文章開放留言', 'ys-admin-menu' ),
			'require_name_email'            => __( '留言必須填名稱與 Email', 'ys-admin-menu' ),
			'comment_registration'          => __( '登入才能留言', 'ys-admin-menu' ),
			'close_comments_for_old_posts'  => __( '自動關閉舊文章的留言', 'ys-admin-menu' ),
			'close_comments_days_old'       => __( '幾天後關閉留言', 'ys-admin-menu' ),
			'show_comments_opt_in'          => __( '留言表單的記住我選項', 'ys-admin-menu' ),
			'thread_comments'               => __( '巢狀留言', 'ys-admin-menu' ),
			'thread_comments_depth'         => __( '巢狀留言層數', 'ys-admin-menu' ),
			'page_comments'                 => __( '留言分頁', 'ys-admin-menu' ),
			'comments_per_page'             => __( '每頁留言數', 'ys-admin-menu' ),
			'default_comments_page'         => __( '留言預設顯示', 'ys-admin-menu' ),
			'comment_order'                 => __( '留言順序', 'ys-admin-menu' ),
			'comments_notify'               => __( '有人留言時寄信通知', 'ys-admin-menu' ),
			'moderation_notify'             => __( '留言待審時寄信通知', 'ys-admin-menu' ),
			'wp_notes_notify'               => __( '有人留註記時寄信通知', 'ys-admin-menu' ),
			'comment_moderation'            => __( '留言都要手動核准', 'ys-admin-menu' ),
			'comment_previously_approved'   => __( '留言者要有核准過的留言', 'ys-admin-menu' ),
			'comment_max_links'             => __( '幾個連結就待審', 'ys-admin-menu' ),
			'moderation_keys'               => __( '待審的關鍵字', 'ys-admin-menu' ),
			'disallowed_keys'               => __( '禁止的關鍵字', 'ys-admin-menu' ),
			'show_avatars'                  => __( '顯示大頭貼', 'ys-admin-menu' ),
			'avatar_rating'                 => __( '大頭貼分級', 'ys-admin-menu' ),
			'avatar_default'                => __( '預設大頭貼', 'ys-admin-menu' ),
			'thumbnail_size_w'              => __( '縮圖寬度', 'ys-admin-menu' ),
			'thumbnail_size_h'              => __( '縮圖高度', 'ys-admin-menu' ),
			'thumbnail_crop'                => __( '縮圖裁切成固定尺寸', 'ys-admin-menu' ),
			'medium_size_w'                 => __( '中型圖寬度', 'ys-admin-menu' ),
			'medium_size_h'                 => __( '中型圖高度', 'ys-admin-menu' ),
			'large_size_w'                  => __( '大型圖寬度', 'ys-admin-menu' ),
			'large_size_h'                  => __( '大型圖高度', 'ys-admin-menu' ),
			'image_default_size'            => __( '圖片預設尺寸', 'ys-admin-menu' ),
			'image_default_align'           => __( '圖片預設對齊', 'ys-admin-menu' ),
			'image_default_link_type'       => __( '圖片預設連結', 'ys-admin-menu' ),
			'uploads_use_yearmonth_folders' => __( '依年月分資料夾', 'ys-admin-menu' ),
			'upload_path'                   => __( '上傳資料夾', 'ys-admin-menu' ),
			'upload_url_path'               => __( '上傳檔案的網址', 'ys-admin-menu' ),
			'permalink_structure'           => __( '固定網址結構', 'ys-admin-menu' ),
			'category_base'                 => __( '分類網址開頭', 'ys-admin-menu' ),
			'tag_base'                      => __( '標籤網址開頭', 'ys-admin-menu' ),
			'wp_page_for_privacy_policy'    => __( '隱私權政策頁面', 'ys-admin-menu' ),
			'template'                      => __( '佈景', 'ys-admin-menu' ),
			'stylesheet'                    => __( '子佈景', 'ys-admin-menu' ),
		];
	}
}
