<?php
/**
 * A product line's description: stored name, SKU, variation attributes (SPEC F3 rule 1).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Builder;

/**
 * Part of the Builder component (SPEC §9). The base is the name stored on the order item, so a
 * product renamed or deleted after the sale still sends its name at sale time (§11 Products).
 */
final class Description {

	/**
	 * The description before the perfacct_line_description filter.
	 *
	 * @param \WC_Order_Item_Product $item Item.
	 */
	public static function for_item( \WC_Order_Item_Product $item ): string {
		$name       = (string) $item->get_name();
		$product    = $item->get_product();
		$attributes = $product ? self::attributes( $item, $product ) : array();
		if ( $attributes ) {
			// WooCommerce stores a variation as "T-shirt - L"; drop that suffix, the attributes say it better.
			$suffix = ' - ' . implode( ', ', array_values( $attributes ) );
			if ( str_ends_with( $name, $suffix ) ) {
				$name = substr( $name, 0, -strlen( $suffix ) );
			}
		}
		if ( $product && '' !== (string) $product->get_sku() ) {
			$name .= ' (' . $product->get_sku() . ')';
		}
		foreach ( $attributes as $label => $value ) {
			$name .= ', ' . $label . ': ' . $value;
		}
		return $name;
	}

	/**
	 * Label => value of each attribute of the item's variation, values from the item's meta.
	 *
	 * @param \WC_Order_Item_Product $item    Item.
	 * @param \WC_Product            $product Its product, which exists.
	 * @return array<string, string>
	 */
	private static function attributes( \WC_Order_Item_Product $item, \WC_Product $product ): array {
		$variation_id = $item->get_variation_id();
		if ( ! $variation_id || ! $product->is_type( 'variation' ) ) {
			return array();
		}
		// The parent holds the attribute objects whose names are the labels of custom attributes.
		$parent = wc_get_product( $product->get_parent_id() );
		$parent = $parent ? $parent : null;
		$out    = array();
		foreach ( array_keys( wc_get_product_variation_attributes( $variation_id ) ) as $key ) {
			$name  = substr( (string) $key, strlen( 'attribute_' ) );
			$value = (string) $item->get_meta( $name );
			if ( '' === $value ) {
				continue;
			}
			if ( taxonomy_exists( $name ) ) {
				$term  = get_term_by( 'slug', $value, $name );
				$value = $term instanceof \WP_Term ? $term->name : $value;
			}
			$out[ wc_attribute_label( $name, $parent ) ] = $value;
		}
		return $out;
	}
}
