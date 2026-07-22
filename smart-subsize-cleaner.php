<?php
/**
 * Plugin Name: Smart Media Subsize Cleaner
 * Plugin URI:  https://mamxanhdigital.vn
 * Description: Dọn dẹp và xóa tất cả các file ảnh con (sub-sizes/thumbnails) cũ trên ổ đĩa server, giải phóng dung lượng Host và cập nhật CSDL an toàn tuyệt đối.
 * Version:     1.2.0
 * Author:      Khánh Toàn
 * Author URI:  https://mamxanhdigital.vn
 * Text Domain: smart-subsize-cleaner
 * License:     GPL-2.0+
 * License URI: http://www.gnu.org/licenses/gpl-2.0.txt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Chống truy cập trực tiếp
}

// -----------------------------------------------------------------------------
// HÀM CHUNG: RENDER CENTRAL DASHBOARD & ĐĂNG KÝ MENU SMART TOOLS
// -----------------------------------------------------------------------------
if ( ! function_exists( 'smart_tools_add_submenu' ) ) {
	function smart_tools_add_submenu( $page_title, $menu_title, $capability, $menu_slug, $callback, $icon = 'dashicons-shield-alt', $position = 80 ) {
		global $menu;
		$parent_slug = 'smart-tools';

		$parent_exists = false;
		if ( ! empty( $menu ) ) {
			foreach ( $menu as $item ) {
				if ( isset( $item[2] ) && $item[2] === $parent_slug ) {
					$parent_exists = true;
					break;
				}
			}
		}

		if ( ! $parent_exists && function_exists( 'smart_tools_render_central_dashboard' ) ) {
			add_menu_page(
				'Smart Tools',
				'Smart Tools',
				$capability,
				$parent_slug,
				'smart_tools_render_central_dashboard',
				$icon,
				$position
			);
			add_submenu_page(
				$parent_slug,
				'Smart Tools Dashboard',
				'📌 Bảng Điều Khiển',
				$capability,
				$parent_slug,
				'smart_tools_render_central_dashboard'
			);
		}

		add_submenu_page(
			$parent_slug,
			$page_title,
			$menu_title,
			$capability,
			$menu_slug,
			$callback
		);
	}
}

class Smart_Subsize_Cleaner {

	private static $instance = null;

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		
		add_action( 'wp_ajax_smart_clean_subsizes_batch', array( $this, 'ajax_clean_subsizes_batch' ) );

		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'add_plugin_action_links' ) );
	}

	public function add_admin_menu() {
		smart_tools_add_submenu(
			__( 'Dọn dẹp Ảnh Con', 'smart-subsize-cleaner' ),
			__( '🧹 Dọn dẹp Ảnh Con', 'smart-subsize-cleaner' ),
			'manage_options',
			'smart-subsize-cleaner',
			array( $this, 'render_cleaner_page' )
		);
	}

	public function add_plugin_action_links( $links ) {
		$cleaner_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=smart-subsize-cleaner' ) ),
			__( 'Dọn dẹp ngay', 'smart-subsize-cleaner' )
		);
		array_unshift( $links, $settings_link ?? $cleaner_link );
		return $links;
	}

	public function enqueue_scripts( $hook ) {
		if ( ! str_contains( $hook, 'smart-subsize-cleaner' ) ) {
			return;
		}

		wp_register_script( 'smart-cleaner-script', false, array( 'jquery' ), '1.0.0', true );
		wp_enqueue_script( 'smart-cleaner-script' );

		wp_localize_script( 'smart-cleaner-script', 'SmartCleanerVars', array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'smart_cleaner_nonce' ),
		) );
	}

	public function ajax_clean_subsizes_batch() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Bạn không có quyền thực hiện tác vụ này.', 'smart-subsize-cleaner' ) ) );
		}

		check_ajax_referer( 'smart_cleaner_nonce', 'nonce' );

		$page     = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
		$per_page = 20;
		$offset   = ( $page - 1 ) * $per_page;

		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image',
			'posts_per_page' => $per_page,
			'offset'         => $offset,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
		);

		$attachments = get_posts( $args );

		if ( empty( $attachments ) ) {
			wp_send_json_success( array(
				'completed'       => true,
				'processed_count' => 0,
				'files_deleted'   => 0,
				'bytes_freed'     => 0,
				'message'         => __( 'Đã hoàn tất quá trình dọn dẹp toàn bộ thư viện media!', 'smart-subsize-cleaner' ),
			) );
		}

		$upload_dir   = wp_upload_dir();
		$base_dir     = realpath( $upload_dir['basedir'] );
		$files_deleted = 0;
		$bytes_freed   = 0;

		foreach ( $attachments as $attachment_id ) {
			$metadata = wp_get_attachment_metadata( $attachment_id );
			if ( empty( $metadata ) || ! is_array( $metadata ) ) {
				continue;
			}

			$main_file = get_attached_file( $attachment_id );
			$main_file_real = $main_file ? realpath( $main_file ) : false;
			$attached_dir   = dirname( $main_file );

			if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
				foreach ( $metadata['sizes'] as $size_key => $size_data ) {
					if ( empty( $size_data['file'] ) ) {
						continue;
					}

					$sub_file_path = $attached_dir . '/' . $size_data['file'];
					
					if ( file_exists( $sub_file_path ) ) {
						$real_sub_path = realpath( $sub_file_path );

						if ( $real_sub_path && $real_sub_path === $main_file_real ) {
							continue;
						}

						if ( $real_sub_path && str_starts_with( $real_sub_path, $base_dir ) ) {
							$file_size = filesize( $real_sub_path );
							if ( wp_delete_file( $real_sub_path ) ) {
								$files_deleted++;
								$bytes_freed += $file_size;
							}
						}
					}
				}

				unset( $metadata['sizes'] );
				wp_update_attachment_metadata( $attachment_id, $metadata );
			}
		}

		wp_send_json_success( array(
			'completed'       => false,
			'processed_count' => count( $attachments ),
			'files_deleted'   => $files_deleted,
			'bytes_freed'     => $bytes_freed,
			'next_page'       => $page + 1,
		) );
	}

	public function render_cleaner_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền truy cập trang này.', 'smart-subsize-cleaner' ) );
		}

		?>
		<style>
			.smart-wrap { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; max-width: 1000px; margin: 20px 20px 40px 0; color: #334155; }
			.smart-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 24px; margin-bottom: 24px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.03); }
			.smart-card-title { font-size: 18px; font-weight: 700; color: #0f172a; margin: 0 0 16px 0; display: flex; align-items: center; gap: 8px; border-bottom: 1px solid #f1f5f9; padding-bottom: 12px; }
		</style>
		<div class="smart-wrap">
			<h1>🧹 Smart Media Subsize Cleaner</h1>
			<p>Công cụ xóa sạch tất cả các file ảnh con (thumbnail, medium, large...) khỏi ổ đĩa và dọn sạch Database.</p>
			
			<div class="smart-card">
				<h2 class="smart-card-title">🧹 Tiến trình Dọn dẹp Dung lượng</h2>
				
				<div style="margin-bottom: 20px;">
					<button type="button" id="smart-start-clean-btn" class="button button-primary button-hero">Bắt đầu Dọn dẹp Ảnh con</button>
					<button type="button" id="smart-stop-clean-btn" class="button button-secondary button-hero" style="display:none;">Tạm dừng</button>
				</div>

				<div id="smart-progress-bar-wrap" style="display:none; background: #f1f5f9; height: 26px; border-radius: 99px; overflow: hidden; margin-bottom: 20px; border: 1px solid #cbd5e1;">
					<div id="smart-progress-bar" style="background: linear-gradient(90deg, #2563eb, #3b82f6); height: 100%; width: 0%; transition: width 0.3s; color: #fff; text-align: center; line-height: 26px; font-weight: 700; font-size: 12px;">0%</div>
				</div>

				<div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px; margin-bottom: 20px;">
					<div style="background: #f8fafc; padding: 15px; border-radius: 8px; border: 1px solid #e2e8f0;">
						<div style="font-size: 12px; color: #64748b; font-weight: 600;">ẢNH ĐÃ KIỂM TRA</div>
						<div id="stat-processed" style="font-size: 24px; font-weight: 800; color: #0f172a;">0</div>
					</div>
					<div style="background: #f8fafc; padding: 15px; border-radius: 8px; border: 1px solid #e2e8f0;">
						<div style="font-size: 12px; color: #64748b; font-weight: 600;">FILE ẢNH CON ĐÃ XÓA</div>
						<div id="stat-deleted" style="font-size: 24px; font-weight: 800; color: #dc2626;">0</div>
					</div>
					<div style="background: #f8fafc; padding: 15px; border-radius: 8px; border: 1px solid #e2e8f0;">
						<div style="font-size: 12px; color: #64748b; font-weight: 600;">DUNG LƯỢNG TIẾT KIỆM</div>
						<div id="stat-freed" style="font-size: 24px; font-weight: 800; color: #16a34a;">0 MB</div>
					</div>
				</div>

				<div id="smart-log-box" style="background: #0f172a; color: #38bdf8; padding: 14px; height: 140px; overflow-y: auto; font-family: monospace; border-radius: 8px; font-size: 13px;">
					<div>[System] Ready to start...</div>
				</div>
			</div>

			<div class="smart-card">
				<h2 class="smart-card-title">📚 Tài liệu & Hướng dẫn sử dụng</h2>
				<h3>1. Chức năng dọn dẹp hàng loạt là gì?</h3>
				<p>Nếu trang web có hàng ngàn bức ảnh con đã sinh ra từ trước gây chiếm dụng hàng chục GB dung lượng đĩa, công cụ này sẽ quét và giải phóng ổ đĩa ngay lập tức.</p>
				<h3>2. Bảo vệ an toàn tệp tin (Path Traversal Protection)</h3>
				<p>Công cụ tích hợp thuật toán realpath() nghiêm ngặt, chỉ xóa ảnh con trong uploads/ và tuyệt đối giữ nguyên file ảnh gốc ban đầu.</p>
				<div style="background: #f8fafc; border-left: 4px solid #2563eb; padding: 12px; margin-top: 15px; border-radius: 4px;">
					<strong>Tác giả:</strong> Khánh Toàn | <strong>Website:</strong> <a href="https://mamxanhdigital.vn" target="_blank">mamxanhdigital.vn</a>
				</div>
			</div>
		</div>

		<script>
		jQuery(document).ready(function($) {
			var isRunning = false, page = 1, totalProcessed = 0, totalDeleted = 0, totalBytesFreed = 0;

			function log(msg) {
				var box = $('#smart-log-box');
				box.append('<div>' + msg + '</div>');
				box.scrollTop(box[0].scrollHeight);
			}

			function formatBytes(bytes) {
				if (bytes === 0) return '0 MB';
				return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
			}

			$('#smart-start-clean-btn').on('click', function() {
				isRunning = true;
				$(this).hide();
				$('#smart-stop-clean-btn').show();
				$('#smart-progress-bar-wrap').show();
				log('[Info] Bắt đầu quá trình dọn dẹp...');
				runBatch();
			});

			$('#smart-stop-clean-btn').on('click', function() {
				isRunning = false;
				$(this).hide();
				$('#smart-start-clean-btn').show().text('Tiếp tục Dọn dẹp');
				log('[Info] Đã tạm dừng bởi người dùng.');
			});

			function runBatch() {
				if (!isRunning) return;

				$.ajax({
					url: SmartCleanerVars.ajaxurl,
					type: 'POST',
					data: {
						action: 'smart_clean_subsizes_batch',
						nonce: SmartCleanerVars.nonce,
						page: page
					},
					success: function(res) {
						if (!res.success) {
							log('[Error] ' + (res.data.message || 'Có lỗi xảy ra!'));
							isRunning = false;
							$('#smart-stop-clean-btn').hide();
							$('#smart-start-clean-btn').show();
							return;
						}

						var data = res.data;
						if (data.completed) {
							log('[Success] ' + data.message);
							isRunning = false;
							$('#smart-stop-clean-btn').hide();
							$('#smart-start-clean-btn').show().text('Bắt đầu Dọn dẹp Ảnh con');
							$('#smart-progress-bar').css('width', '100%').text('Hoàn tất!');
							return;
						}

						totalProcessed += data.processed_count;
						totalDeleted += data.files_deleted;
						totalBytesFreed += data.bytes_freed;
						page = data.next_page;

						$('#stat-processed').text(totalProcessed);
						$('#stat-deleted').text(totalDeleted);
						$('#stat-freed').text(formatBytes(totalBytesFreed));

						log('[Batch ' + (page-1) + '] Xử lý ' + data.processed_count + ' ảnh | Đã xóa ' + data.files_deleted + ' file con (' + formatBytes(data.bytes_freed) + ')');

						if (isRunning) runBatch();
					},
					error: function(xhr, status, error) {
						log('[Error] Connection error: ' + error);
						isRunning = false;
						$('#smart-stop-clean-btn').hide();
						$('#smart-start-clean-btn').show();
					}
				});
			}
		});
		</script>
		<?php
	}
}

Smart_Subsize_Cleaner::get_instance();
