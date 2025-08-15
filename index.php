<?php
header( 'Content-Type: application/json; charset=utf-8' );

if( ! defined( 'TT_DB_HOST' ) ) define( 'TT_DB_HOST', 'localhost' );
if( ! defined( 'TT_DB_NAME' ) ) define( 'TT_DB_NAME', 'test_task' );
if( ! defined( 'TT_DB_USER' ) ) define( 'TT_DB_USER', 'root' );
if( ! defined( 'TT_DB_PASS' ) ) define( 'TT_DB_PASS', '' );
if( ! defined( 'TT_DB_CHARSET' ) ) define( 'TT_DB_CHARSET', 'utf8mb4' );
if( ! defined( 'TT_TABLE_NAME' ) ) define( 'TT_TABLE_NAME', 'users' );
if( ! defined( 'TT_AUTH_TOKEN' ) ) define( 'TT_AUTH_TOKEN', '' );

if( ! class_exists( 'TT_EXTERNAL_HANDLER' ) ) {
	class TT_EXTERNAL_HANDLER {
		private $mysqli;
		
		public function run() {
			if( $_SERVER['REQUEST_METHOD'] !== 'POST' ) {
				return $this->json_response( 405, [ 'status' => 'error', 'message' => 'Method not allowed' ] );
			}
			
			if( ! $this->auth_check() ) {
				return $this->json_response( 401, [ 'status' => 'error', 'message' => 'Unauthorized' ] );
			}
			
			$data = $this->parse_json();
			if( ! is_array( $data ) ) {
				return $this->json_response( 400, [ 'status' => 'error', 'message' => 'Invalid JSON' ] );
			}
			
			$first = $this->sanitize_text( $data['first_name'] ?? '' );
			$last  = $this->sanitize_text( $data['last_name'] ?? '' );
			$email = $this->sanitize_email( $data['email'] ?? '' );
			$phone = $this->sanitize_text( $data['phone'] ?? '' );
			$addr  = $this->sanitize_text( $data['address'] ?? '' );
			
			$errors = [];
			if( $first === '' ) $errors[] = 'First name is required';
			if( $last === '' ) $errors[] = 'Last name is required';
			if( $email === '' || ! $this->valid_email( $email ) ) $errors[] = 'Valid email is required';
			if( $phone === '' || ! $this->valid_phone( $phone ) ) $errors[] = 'Valid phone is required';
			if( $addr === '' ) $errors[] = 'Address is required';
			
			if( ! empty( $errors ) ) {
				return $this->json_response( 422, [ 'status' => 'error', 'message' => implode( '. ', $errors ) ] );
			}
			
			if( ! $this->connect() ) {
				return $this->json_response( 500, [ 'status' => 'error', 'message' => 'DB connection failed' ] );
			}
			
			if( ! $this->create_table() ) {
				$this->close();
				
				return $this->json_response( 500, [ 'status' => 'error', 'message' => 'Failed to ensure table' ] );
			}
			
			if( ! $this->insert_row( $first, $last, $email, $phone, $addr ) ) {
				$this->close();
				
				return $this->json_response( 500, [ 'status' => 'error', 'message' => 'Insert failed' ] );
			}
			
			$this->close();
			
			return $this->json_response( 201, [ 'status' => 'ok' ] );
		}
		
		private function auth_check(): bool {
			$incoming = '';
			if( isset( $_SERVER['HTTP_X_AUTH_TOKEN'] ) ) {
				$incoming = $_SERVER['HTTP_X_AUTH_TOKEN'];
			}
			if( ! empty( TT_AUTH_TOKEN ) && $incoming !== TT_AUTH_TOKEN ) {
				return false;
			}
			
			return true;
		}
		
		private function parse_json() {
			$raw = file_get_contents( 'php://input' );
			
			return json_decode( $raw, true );
		}
		
		private function sanitize_text( $v ): string {
			$v = is_string( $v ) ? $v : '';
			$v = trim( $v );
			
			return preg_replace( '/[\x00-\x1F\x7F]/u', '', $v );
		}
		
		private function sanitize_email( $v ): string {
			$v = filter_var( $v, FILTER_SANITIZE_EMAIL );
			
			return $v ?: '';
		}
		
		private function valid_email( $v ): bool {
			return (bool) filter_var( $v, FILTER_VALIDATE_EMAIL );
		}
		
		private function valid_phone( $v ): bool {
			return (bool) preg_match( '/^[+]?[- 0-9()]{7,20}$/', $v );
		}
		
		private function connect(): bool {
			$this->mysqli = @mysqli_init();
			if( ! $this->mysqli ) {
				return false;
			}
			if( ! @$this->mysqli->real_connect( TT_DB_HOST, TT_DB_USER, TT_DB_PASS, TT_DB_NAME ) ) {
				return false;
			}
			@$this->mysqli->set_charset( TT_DB_CHARSET );
			
			return true;
		}
		
		private function create_table(): bool {
			$tbl = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) TT_TABLE_NAME );
			if( $tbl === '' ) return false;
			$db_charset_safe = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) TT_DB_CHARSET );
			if( $db_charset_safe === '' ) $db_charset_safe = 'utf8mb4';
			$sql = "CREATE TABLE IF NOT EXISTS `{$tbl}` (
					  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
					  `first_name` VARCHAR(100) NOT NULL,
					  `last_name` VARCHAR(100) NOT NULL,
					  `email` VARCHAR(190) NOT NULL,
					  `phone` VARCHAR(50) NOT NULL,
					  `address` VARCHAR(255) NOT NULL,
					  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
					  PRIMARY KEY (`id`),
					  KEY `idx_email` (`email`)
					) ENGINE=InnoDB DEFAULT CHARSET={$db_charset_safe};";
			
			return (bool) $this->mysqli->query( $sql );
		}
		
		private function insert_row( string $first, string $last, string $email, string $phone, string $addr ): bool {
			$tbl  = TT_TABLE_NAME;
			$stmt = $this->mysqli->prepare( "INSERT INTO `{$tbl}` (first_name, last_name, email, phone, address) VALUES (?, ?, ?, ?, ?)" );
			if( ! $stmt ) return false;
			$ok = $stmt->bind_param( 'sssss', $first, $last, $email, $phone, $addr ) && $stmt->execute();
			$stmt->close();
			
			return $ok;
		}
		
		private function json_response( int $code, array $payload ) {
			http_response_code( $code );
			echo json_encode( $payload );
			
			return null;
		}
		
		private function close(): void {
			if( $this->mysqli ) {
				$this->mysqli->close();
				$this->mysqli = null;
			}
		}
	}
}

$handler = new TT_EXTERNAL_HANDLER();
$handler->run();
