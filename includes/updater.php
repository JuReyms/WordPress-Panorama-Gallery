<?php
/**
 * Mises à jour depuis les releases GitHub du dépôt public, sans passer par le répertoire de WordPress.org.
 *
 * L'en-tête « Update URI » de l'extension désigne github.com : WordPress demande alors la mise à jour
 * au filtre update_plugins_github.com au lieu de WordPress.org. La dernière release publiée par
 * bin/release.sh porte le zip panorama-gallery-X.Y.Z.zip ; WordPress le propose comme une mise à jour
 * ordinaire, et l'applique seul si les mises à jour automatiques sont activées pour l'extension.
 *
 * @package PanoramaGallery
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PANORAMA_GALLERY_REPO', 'JuReyms/WordPress-Panorama-Gallery' );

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
			$prefix = 'https://github.com/' . PANORAMA_GALLERY_REPO . '/releases/download/';
			foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
				// Seul le zip construit par bin/release.sh, téléchargé depuis ce dépôt, est accepté.
				if ( is_array( $asset ) && 'panorama-gallery-' . $version . '.zip' === ( $asset['name'] ?? '' ) && 0 === strpos( (string) ( $asset['browser_download_url'] ?? '' ), $prefix ) ) {
					$release = array(
						'version' => $version,
						'package' => (string) $asset['browser_download_url'],
						'url'     => (string) ( $data['html_url'] ?? 'https://github.com/' . PANORAMA_GALLERY_REPO ),
						'notes'   => (string) ( $data['body'] ?? '' ),
						'date'    => (string) ( $data['published_at'] ?? '' ),
					);
				}
			}
		}
	}
	set_site_transient( 'panorama_gallery_release', $release, $release ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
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
			return $update;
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
