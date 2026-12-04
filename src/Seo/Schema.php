<?php
/**
 * Product JSON-LD: `name` is the product name (post title), not the SEO title (`... — купить в Украине | Vextra`).
 * `category` is plain text (entities decoded, SEO-007). `brand` = `{"@type":"Brand","name":...}` of the product's one brand
 * (`ProductBrand`, the same term the PDP shows), on the Product / ProductGroup node and on every `hasVariant` Product with offers; absent
 * when the product has no brand in its language (TASK-064). Everything else (sku, offers, description) is left as Rank Math builds it.
 * WebPage/ItemPage keep the SEO title. Non-default language home: the WebSite node gets its own `@id` + `SearchAction` target
 * (`<home>/ru/#website`, `<home>/ru/?s=`), references in other nodes follow (SEO-011).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Seo;

use Vextra\Core\Catalog\SalePage;
use Vextra\Core\Integrations\RankMath\RankMath;

final class Schema {

	/**
	 * Rank Math adapter.
	 *
	 * @var RankMath
	 */
	private RankMath $rank_math;

	/**
	 * Brand resolver (null = no brand in the schema).
	 *
	 * @var ProductBrand|null
	 */
	private ?ProductBrand $brand;

	public function __construct( RankMath $rank_math, ?ProductBrand $brand = null ) {
		$this->rank_math = $rank_math;
		$this->brand     = $brand;
	}

	public function register(): void {
		$this->rank_math->filter_product_entity( [ $this, 'product' ] );
		$this->rank_math->filter_social_tag( 'facebook', 'og_image', [ $this, 'remember_og_image' ] );
		$this->rank_math->filter_social_tag( 'twitter', 'twitter_image', [ $this, 'mirror_twitter_image' ] );
		$this->rank_math->filter_add_global_entities( [ $this, 'page_global_entities' ] );
		$this->rank_math->filter_json_ld( [ $this, 'home_graph' ] );
		$this->rank_math->filter_json_ld( [ $this, 'sale_graph' ] );
		$this->rank_math->filter_json_ld( [ $this, 'product_ratings' ] );
		$this->rank_math->filter_json_ld( [ $this, 'product_category' ] );
	}

	/**
	 * Open Graph image printed for this request (Rank Math prints og:* before twitter:*).
	 *
	 * @var string
	 */
	private string $og_image = '';

	/**
	 * Remember the og:image.
	 *
	 * @param mixed $url Image URL.
	 * @return mixed
	 */
	public function remember_og_image( $url ) {
		if ( is_string( $url ) && '' !== $url && '' === $this->og_image ) {
			$this->og_image = $url;
		}
		return $url;
	}

	/**
	 * Mirror og:image into twitter:image when twitter:image is only the site default (categories with a thumbnail, etc.). Own twitter images are kept.
	 *
	 * @param mixed $url Twitter image URL.
	 * @return mixed
	 */
	public function mirror_twitter_image( $url ) {
		if ( ! is_string( $url ) || '' === $this->og_image || $url === $this->og_image ) {
			return $url;
		}
		$default_id = (int) $this->rank_math->stored_titles_setting( 'open_graph_image_id' );
		$default    = $default_id > 0 ? (string) wp_get_attachment_url( $default_id ) : (string) $this->rank_math->stored_titles_setting( 'open_graph_image' );
		return '' !== $default && $url === $default ? $this->og_image : $url;
	}

	/**
	 * Pages (TASK-048): the page default schema is `off` (no Article, no Person author), but WebPage, WebSite and Organization stay in the graph.
	 *
	 * @param mixed $add Rank Math decision.
	 * @return mixed
	 */
	public function page_global_entities( $add ) {
		return is_singular( 'page' ) && ! post_password_required() ? true : $add;
	}

	/**
	 * Home page (every language) is a plain WebPage: Rank Math's default page schema (Article + Person author with the admin's
	 * Gravatar and `sameAs` = site URL) is removed. Organization, WebSite, WebPage and the breadcrumbs stay.
	 *
	 * @param mixed $graph JSON-LD nodes keyed by Rank Math.
	 * @return mixed
	 */
	public function home_graph( $graph ) {
		if ( ! is_array( $graph ) ) {
			return $graph;
		}

		// WebSite.url of every language ends with a slash (`/ru/`), like the canonical (Rank Math prints `/ru`).
		$renamed = [];
		foreach ( $graph as $key => $node ) {
			if ( is_array( $node ) && in_array( 'WebSite', (array) ( $node['@type'] ?? [] ), true ) && ! empty( $node['url'] ) && is_string( $node['url'] ) ) {
				$graph[ $key ]['url'] = trailingslashit( $node['url'] );
				$renamed              = $this->language_website( $graph[ $key ] );
				if ( [] !== $renamed ) {
					$graph[ $key ] = $renamed['node'];
				}
			}
		}
		if ( [] !== $renamed ) {
			$graph = $this->replace_ref( $graph, $renamed['old'], $renamed['new'] );
		}

		if ( ! is_front_page() ) {
			return $graph;
		}
		foreach ( $graph as $key => $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$types = array_map( 'strval', (array) ( $node['@type'] ?? [] ) );
			$id    = (string) ( $node['@id'] ?? '' );
			if ( array_intersect( $types, [ 'Article', 'BlogPosting', 'NewsArticle' ] ) || ( in_array( 'Person', $types, true ) && str_ends_with( $id, '#author' ) ) ) {
				unset( $graph[ $key ] );
			}
		}
		return $graph;
	}

	/**
	 * WebSite node of a NON-default language home (`url` differs from the site home): own `@id` (`<lang home>#website`) and the search target of
	 * that language (`<lang home>?s={search_term_string}`). The default language is untouched.
	 *
	 * @param array<string,mixed> $node WebSite node (url already with a trailing slash).
	 * @return array{node:array<string,mixed>,old:string,new:string}|array{} Empty when nothing changes.
	 */
	private function language_website( array $node ): array {
		$home = trailingslashit( (string) get_option( 'home' ) );
		$url  = (string) $node['url'];
		if ( $url === $home || ! str_starts_with( $url, $home ) || empty( $node['@id'] ) || ! is_string( $node['@id'] ) ) {
			return [];
		}
		$old         = $node['@id'];
		$node['@id'] = $url . '#website';
		if ( isset( $node['potentialAction'] ) && is_array( $node['potentialAction'] ) && isset( $node['potentialAction']['target'] ) && is_string( $node['potentialAction']['target'] ) ) {
			$node['potentialAction']['target'] = $url . '?s={search_term_string}';
		}
		return [
			'node' => $node,
			'old'  => $old,
			'new'  => $node['@id'],
		];
	}

	/**
	 * Re-point every `{"@id": old}` reference (a node that holds only the `@id`) to the new id.
	 *
	 * @param array<mixed> $data Graph part.
	 * @param string       $old  Old `@id`.
	 * @param string       $replacement New `@id`.
	 * @return array<mixed>
	 */
	private function replace_ref( array $data, string $old, string $replacement ): array {
		if ( 1 === count( $data ) && isset( $data['@id'] ) && $data['@id'] === $old ) {
			return [ '@id' => $replacement ];
		}
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = $this->replace_ref( $value, $old, $replacement );
			}
		}
		return $data;
	}

	/**
	 * Sale pages (`vx_sale_pages`, UA + RU) are listing pages: Rank Math's default page schema (Article + Person author) is removed and the
	 * WebPage node becomes a CollectionPage. Organization, WebSite and the breadcrumbs stay.
	 *
	 * @param mixed $graph JSON-LD nodes keyed by Rank Math.
	 * @return mixed
	 */
	public function sale_graph( $graph ) {
		if ( ! is_array( $graph ) || ! class_exists( SalePage::class ) || ! SalePage::is_sale_page() ) {
			return $graph;
		}
		foreach ( $graph as $key => $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$types = array_map( 'strval', (array) ( $node['@type'] ?? [] ) );
			$id    = (string) ( $node['@id'] ?? '' );
			if ( array_intersect( $types, [ 'Article', 'BlogPosting', 'NewsArticle' ] ) || ( in_array( 'Person', $types, true ) && str_ends_with( $id, '#author' ) ) ) {
				unset( $graph[ $key ] );
			} elseif ( in_array( 'WebPage', $types, true ) ) {
				$graph[ $key ]['@type'] = 'CollectionPage';
			}
		}
		return $graph;
	}

	/**
	 * Product entity filter.
	 *
	 * @param mixed $entity Product JSON-LD node.
	 * @return mixed
	 */
	public function product( $entity ) {
		if ( ! is_array( $entity ) || ! is_singular( 'product' ) ) {
			return $entity;
		}
		$id   = (int) get_queried_object_id();
		$name = trim( wp_strip_all_tags( (string) get_post_field( 'post_title', $id, 'raw' ) ) );
		if ( '' !== $name ) {
			$entity['name'] = $name;
		}
		return $this->with_brand( $entity, $id );
	}

	/**
	 * Add `brand` to the Product / ProductGroup node and to every variant Product that carries offers.
	 *
	 * @param array<string,mixed> $entity Product node.
	 * @param int                 $id     Product ID.
	 * @return array<string,mixed>
	 */
	private function with_brand( array $entity, int $id ): array {
		unset( $entity['brand'] );
		$term = null !== $this->brand ? $this->brand->of( $id ) : null;
		$name = $term instanceof \WP_Term ? ProductBrand::plain_name( $term ) : '';
		if ( '' === $name ) {
			return $entity;
		}
		$brand           = [
			'@type' => 'Brand',
			'name'  => $name,
		];
		$entity['brand'] = $brand;
		if ( isset( $entity['hasVariant'] ) && is_array( $entity['hasVariant'] ) ) {
			foreach ( $entity['hasVariant'] as $i => $variant ) {
				if ( is_array( $variant ) && ! empty( $variant['offers'] ) ) {
					$entity['hasVariant'][ $i ]['brand'] = $brand;
				}
			}
		}
		return $entity;
	}

	/**
	 * `category` of a Product node is plain text (SEO-007). Rank Math prints the JSON through `wp_kses_post_deep()`, which turns a raw `>` into `&gt;`
	 * AFTER every filter, so the level separator ` > ` is replaced by ` / ` (survives kses) and the term-name entities are decoded.
	 * A literal `&` inside a category name is still printed as `&amp;` by Rank Math (not fixable from here, cosmetic: `category` is optional).
	 *
	 * @param mixed $graph JSON-LD nodes.
	 * @return mixed
	 */
	public function product_category( $graph ) {
		if ( ! is_array( $graph ) || ! is_singular( 'product' ) ) {
			return $graph;
		}
		foreach ( $graph as $key => $node ) {
			if ( is_array( $node ) && isset( $node['category'] ) && is_string( $node['category'] ) && array_intersect( [ 'Product', 'ProductGroup' ], (array) ( $node['@type'] ?? [] ) ) ) {
				$text                      = html_entity_decode( $node['category'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$graph[ $key ]['category'] = str_replace( ' > ', ' / ', $text );
			}
		}
		return $graph;
	}

	/**
	 * Google review snippet policy: a Product with no approved review must not carry `aggregateRating` / `review` (TASK-044a fix round 1).
	 * Stored Woo counters can be stale or imported; the approved reviews are the truth (`Product\ReviewsData::approved_count()`, memoised by the page).
	 *
	 * @param mixed $graph JSON-LD nodes.
	 * @return mixed
	 */
	public function product_ratings( $graph ) {
		if ( ! is_array( $graph ) || ! is_singular( 'product' ) ) {
			return $graph;
		}
		$id = (int) get_queried_object_id();
		foreach ( $graph as $key => $node ) {
			if ( ! is_array( $node ) || ( ! isset( $node['aggregateRating'] ) && ! isset( $node['review'] ) ) || ! array_intersect( [ 'Product', 'ProductGroup' ], (array) ( $node['@type'] ?? [] ) ) ) {
				continue;
			}
			if ( 0 === \Vextra\Core\Product\ReviewsData::approved_count( $id ) ) {
				unset( $graph[ $key ]['aggregateRating'], $graph[ $key ]['review'] );
			}
		}
		return $graph;
	}
}
