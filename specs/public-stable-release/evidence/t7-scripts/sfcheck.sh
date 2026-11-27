#!/bin/sh
# sfcheck.sh <label>: product page with the element, cart with the cart placement (throwaway shop)
q() { mysql -h127.0.0.1 -uroot -proot shopware -N -e "$1" 2>/dev/null; }
P=$(q "select lower(hex(pc.product_id)) from product_category pc join product p on p.id=pc.product_id and p.parent_id is null where pc.category_id=unhex('2185182cbbd4462ea844abeb2a438b33') order by p.product_number limit 1")
J=/tmp/sf-cookies.txt; rm -f $J
code=$(curl -s -L -o /tmp/sf-product.html -w '%{http_code}' -c $J -b $J "http://localhost/detail/$P")
echo "== $1"
echo "product page: HTTP $code, element blocks: $(grep -c 'cms-element-mn-recommendations' /tmp/sf-product.html), setup markers: $(grep -o 'data-mn-recommendation-setup' /tmp/sf-product.html | wc -l), recommended product boxes: $(grep -o 'data-mn-recommendation-product' /tmp/sf-product.html | wc -l), heading: $(grep -c 'Similar products (T7)' /tmp/sf-product.html)"
code=$(curl -s -o /dev/null -w '%{http_code}' -c $J -b $J -X POST "http://localhost/checkout/line-item/add" --data "lineItems[$P][id]=$P&lineItems[$P][type]=product&lineItems[$P][referencedId]=$P&lineItems[$P][quantity]=1&redirectTo=frontend.checkout.cart.page")
code2=$(curl -s -L -o /tmp/sf-cart.html -w '%{http_code}' -c $J -b $J "http://localhost/checkout/cart")
echo "add to cart: HTTP $code; cart page: HTTP $code2, cart placement markers: $(grep -o 'data-mn-recommendation-placement="cart"' /tmp/sf-cart.html | wc -l), heading: $(grep -c 'Similar products (T7)' /tmp/sf-cart.html), line items: $(grep -o 'line-item-label' /tmp/sf-cart.html | wc -l)"
echo "php errors in pages: $(grep -ciE 'Fatal error|Exception|Twig\\\\Error' /tmp/sf-product.html /tmp/sf-cart.html | tr '\n' ' ')"
