/*
 * Product and category assignment cards (R13, R15).
 *   component/mn-recommendations-assignment-card  ordered setup list, shared by both cards
 *   sw-product-detail, sw-category-detail          load the assignments with the entity
 *   sw-product-detail-cross-selling                product card with the "Applies:" line
 *   sw-category-detail-products                    category card on the products tab
 * The overridden core members and blocks are listed in tests/ci/admin-overrides.json.
 * Snippets in ./snippet are loaded by the administration snippet finder.
 */
import './component/mn-recommendations-assignment-card';
import './sw-product-detail';
import './sw-product-detail-cross-selling';
import './sw-category-detail';
import './sw-category-detail-products';
