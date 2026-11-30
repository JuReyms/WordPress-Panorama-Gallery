<?php
/**
 * Mises à jour depuis les releases GitHub du dépôt public, sans passer par le répertoire de WordPress.org.
 *
 * L'en-tête « Update URI » de l'extension désigne github.com : WordPress demande alors la mise à jour
 * au filtre update_plugins_github.com au lieu de WordPress.org. La dernière release publiée par
 * bin/release.sh porte le zip panorama-gallery-X.Y.Z.zip ; WordPress le propose comme une mise à jour
 * ordinaire, et l'applique seul si les mises à jour automatiques sont activées pour l'extension.
 *
 * Chaque zip est signé (Ed25519) par bin/sign.mjs avec une clé privée qui ne quitte pas la machine de
 * l'auteur. Avant d'installer, l'extension télécharge le zip et sa signature (.sig, jointe à la release)
 * et refuse la mise à jour si la signature ne correspond pas à la clé publique ci-dessous. Un compte
 * GitHub piraté ne suffit donc pas à installer du code : il faudrait aussi la clé privée.
 *
 * @package PanoramaGallery
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PANORAMA_GALLERY_REPO', 'JuReyms/WordPress-Panorama-Gallery' );

/**
 * Adresses de téléchargement acceptées : le dépôt actuel et son futur nom, lfg-panorama-gallery.
 * Après le renommage, GitHub redirige l'ancienne adresse de l'API et donne les zips sous le nouveau nom.
 * La signature reste exigée dans les deux cas : un dépôt recréé sous l'ancien nom ne pourrait rien installer.
 *
 * @return string[]
 */
function panorama_gallery_download_prefixes() {
	return array(
		'https://github.com/' . PANORAMA_GALLERY_REPO . '/releases/download/',
		'https://github.com/JuReyms/lfg-panorama-gallery/releases/download/',
	);
}

/**
 * Vrai si l'adresse est celle d'un fichier de release de ce dépôt (sous l'un de ses noms).
 *
 * @param string $url Adresse à vérifier.
 * @return bool
 */
function panorama_gallery_is_release_url( $url ) {
	foreach ( panorama_gallery_download_prefixes() as $prefix ) {
		if ( 0 === strpos( (string) $url, $prefix ) ) {
			return true;
		}
	}
	return false;
}

// Clé publique de signature des releases (node bin/sign.mjs --public). La changer demande une version installée à la main.
define( 'PANORAMA_GALLERY_RELEASE_KEY', 'AiBshZ6LgN1gdGjPOQCOpcQGfAMsl6EvkSKepKFmklg=' );

/**
 * Dernière release : version, zip, page et notes. Tableau vide si GitHub ne répond pas
 * ou si la release n'a pas le zip attendu. Gardée 6 heures (1 heure après un échec).
 *
 * @return array
 */
function panorama_gallery_latest_release() {
	$cached = get_site_transient( 'panorama_gallery_release' );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$release  = array();
	$response = wp_remote_get(
		'https://api.github.com/repos/' . PANORAMA_GALLERY_REPO . '/releases/latest',
		array(
			'timeout' => 10,
			'headers' => array(
				'Accept'     => 'application/vnd.github+json',
				'User-Agent' => 'panorama-gallery-updater',
			),
		)
	);
	if ( 200 === wp_remote_retrieve_response_code( $response ) ) {
		$data    = json_decode( wp_remote_retrieve_body( $response ), true );
		$version = is_array( $data ) ? ltrim( (string) ( $data['tag_name'] ?? '' ), 'v' ) : '';
		if ( preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			$files = array();
			foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
				if ( is_array( $asset ) && panorama_gallery_is_release_url( (string) ( $asset['browser_download_url'] ?? '' ) ) ) {
					$files[ (string) ( $asset['name'] ?? '' ) ] = (string) $asset['browser_download_url'];
				}
			}
			// Seul le zip construit par bin/release.sh, avec sa signature, téléchargés depuis ce dépôt, est proposé.
			$zip = 'panorama-gallery-' . $version . '.zip';
			if ( isset( $files[ $zip ], $files[ $zip . '.sig' ] ) ) {
				$release = array(
					'version'   => $version,
					'package'   => $files[ $zip ],
					'signature' => $files[ $zip . '.sig' ],
					'url'       => (string) ( $data['html_url'] ?? 'https://github.com/' . PANORAMA_GALLERY_REPO ),
					'notes'     => (string) ( $data['body'] ?? '' ),
					'date'      => (string) ( $data['published_at'] ?? '' ),
				);
			}
		}
	}
	// Après un échec (GitHub injoignable, ou réponse en cache d'une release sans signature), nouvel essai dans 15 minutes.
	set_site_transient( 'panorama_gallery_release', $release, $release ? 6 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS );
	return $release;
}

/**
 * Proposition de mise à jour pour WordPress, qui compare lui-même les versions.
 */
add_filter(
	'update_plugins_github.com',
	function ( $update, $plugin_data, $plugin_file ) {
		if ( plugin_basename( PANORAMA_GALLERY_FILE ) !== $plugin_file ) {
			return $update;
		}
		$release = panorama_gallery_latest_release();
		if ( ! $release ) {
			// Pas de release valable pour l'instant : on dit quand même à WordPress que l'extension se met à jour,
			// sans nouvelle version. Sinon il la croit non gérée et retire le lien « mises à jour automatiques ».
			return array(
				'slug'    => 'panorama-gallery',
				'version' => (string) ( $plugin_data['Version'] ?? PANORAMA_GALLERY_VERSION ),
				'url'     => 'https://github.com/' . PANORAMA_GALLERY_REPO,
				'package' => '',
			);
		}
		return array(
			'slug'    => 'panorama-gallery',
			'version' => $release['version'],
			'url'     => $release['url'],
			'package' => $release['package'],
		);
	},
	10,
	3
);

/**
 * Vrai si le fichier est bien signé par la clé de l'auteur (signature Ed25519 en base64).
 *
 * @param string $file      Chemin du zip téléchargé.
 * @param string $signature Signature en base64.
 * @return bool
 */
function panorama_gallery_signature_valid( $file, $signature ) {
	$signature = base64_decode( trim( $signature ), true );
	$key       = base64_decode( PANORAMA_GALLERY_RELEASE_KEY, true );
	if ( false === $signature || false === $key || 64 !== strlen( $signature ) || 32 !== strlen( $key ) || ! is_readable( $file ) || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
		return false;
	}
	try {
		return sodium_crypto_sign_verify_detached( $signature, (string) file_get_contents( $file ), $key ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Fichier local.
	} catch ( Exception $e ) {
		return false;
	}
}

/**
 * Avant toute installation du zip de la release : téléchargement, puis vérification de la signature.
 * Un zip mal signé ou sans signature est supprimé et la mise à jour s'arrête, l'extension en place reste.
 */
add_filter(
	'upgrader_pre_download',
	function ( $reply, $package ) {
		if ( false !== $reply || ! is_string( $package ) || ! panorama_gallery_is_release_url( $package ) ) {
			return $reply;
		}
		$failed = new WP_Error( 'panorama_gallery_signature', __( 'Mise à jour refusée : le zip de Panorama Gallery n’est pas signé par la clé de l’auteur.', 'panorama-gallery-block-wp' ) );
		$release = panorama_gallery_latest_release();
		if ( empty( $release['signature'] ) || $release['package'] !== $package ) {
			return $failed;
		}
		$signature = wp_remote_get( $release['signature'], array( 'timeout' => 15 ) );
		if ( 200 !== wp_remote_retrieve_response_code( $signature ) ) {
			return $failed;
		}
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file = download_url( $package, 300 );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! panorama_gallery_signature_valid( $file, wp_remote_retrieve_body( $signature ) ) ) {
			wp_delete_file( $file );
			return $failed;
		}
		return $file;
	},
	10,
	2
);

/**
 * Fenêtre « Voir les détails » de la mise à jour : notes de la release.
 */
add_filter(
	'plugins_api',
	function ( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || 'panorama-gallery' !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$release = panorama_gallery_latest_release();
		if ( ! $release ) {
			return $result;
		}
		return (object) array(
			'name'          => 'LFG - Panorama Gallery',
			'slug'          => 'panorama-gallery',
			'version'       => $release['version'],
			'author'        => 'La Ferme Graphique',
			'homepage'      => $release['url'],
			'download_link' => $release['package'],
			'last_updated'  => $release['date'],
			'sections'      => array( 'changelog' => wpautop( esc_html( $release['notes'] ) ) ),
		);
	},
	10,
	3
);

// « Rechercher des mises à jour » (Tableau de bord → Mises à jour) relit GitHub tout de suite ;
// après une mise à jour, la prochaine vérification aussi.
add_action(
	'load-update-core.php',
	function () {
		if ( isset( $_GET['force-check'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Lecture seule.
			delete_site_transient( 'panorama_gallery_release' );
		}
	}
);
add_action(
	'upgrader_process_complete',
	function () {
		delete_site_transient( 'panorama_gallery_release' );
	}
);
