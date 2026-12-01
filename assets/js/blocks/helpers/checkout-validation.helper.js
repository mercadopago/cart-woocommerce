import { select, dispatch } from '@wordpress/data';
import { CART_STORE_KEY, VALIDATION_STORE_KEY } from '@woocommerce/block-data';
import { getBlocksCheckoutValidation } from '../../checkouts/super-token/adapters/validation/checkoutValidationPolicy';

/** Use WooCommerce's verdict; field values are read only to classify empty-field metrics. */
export const getCheckoutValidation = () => getBlocksCheckoutValidation(
  select(VALIDATION_STORE_KEY),
  () => dispatch(VALIDATION_STORE_KEY).showAllValidationErrors(),
  () => select(CART_STORE_KEY).getCustomerData(),
);
