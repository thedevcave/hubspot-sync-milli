---
layout: page
title: HubSpot Setup Guide
nav_order: 6
---

# HubSpot Setup

## Service Key

The plugin authenticates with a HubSpot **Service Key**. Service Keys replace legacy private apps: HubSpot no longer lets you create legacy private apps, and existing ones should be phased out. Unlike a private app, a Service Key isn't tied to the person who created it, and it can be rotated.

### Create the key

1. In HubSpot, go to **Settings > Integrations > Service Keys** (or **Development > Keys > Service Keys**). You need Super Admin or Developer Tools access.
2. Create a key named e.g. "WooCommerce - HubSpot Sync Milli" with these scopes:

   | Scope | Used for |
   |---|---|
   | `crm.objects.contacts.read` / `.write` | Contacts, `purchased_demo_unit` |
   | `crm.objects.companies.read` / `.write` | VA station lookup, HCP company by domain, `purchased_demo_unit` |
   | `crm.objects.deals.read` / `.write` | Deals, deal type, line item and company associations |
   | `crm.objects.line_items.read` / `.write` | Order and cart line items |
   | `e-commerce` | Finding HubSpot Products by SKU |
   | `crm.objects.custom.read` / `.write` | Devices custom object |

   A key can only be given scopes that the user creating it already has. Service Keys don't support webhooks; this plugin doesn't use any.

### Switch the plugin over

1. In WordPress, go to the plugin settings and paste the key into **HubSpot Service Key** (the field that held the private app token).
2. Click **Test Connection**. It reads one record of each object the plugin uses and names any missing scope. (It can't check write scopes without writing data, so confirm those on the key.)
3. Save, then place a test order and check the deal, line items and company in HubSpot.
4. Once orders sync correctly on every site using the plugin, delete the legacy private app in HubSpot.

### Rotating the key

Use **Rotate** on the key in HubSpot, paste the new key into the plugin settings, and click **Test Connection**. HubSpot keeps the old key working for 7 days after rotation, so there's time to update every site.

---

# HubSpot Custom Properties Setup

To ensure the abandoned cart sync functionality works correctly, you need to configure the following custom properties in your HubSpot account:

## Required Deal Properties

1. **cart_hash**
   - Property Name: `cart_hash`
   - Property Type: Single-line text
   - Description: Unique identifier for abandoned cart tracking
   - Used to link abandoned carts to converted orders

2. **order_source** 
   - Property Name: `order_source`
   - Property Type: Single-line text  
   - Description: Source of the order (abandoned_cart, converted_from_abandoned_cart, etc.)

## Optional Deal Properties

These properties are used if available but won't cause errors if missing:

3. **tax_amount**
   - Property Name: `tax_amount`
   - Property Type: Number
   - Description: Tax amount for the order

4. **discount_amount**
   - Property Name: `discount_amount` 
   - Property Type: Number
   - Description: Discount amount applied

5. **coupon_codes**
   - Property Name: `coupon_codes`
   - Property Type: Single-line text
   - Description: Coupon codes applied to the order

6. **products**
   - Property Name: `products`
   - Property Type: **Multi-line text** (NOT single-line text)
   - Description: List of products in the cart/order
   - **Important**: Must be multi-line text to handle longer product lists

## Clinic Order Properties

Used to tell order types apart and link VA orders to their centers:

| Object | Property | Type | Values / notes |
|---|---|---|---|
| Deal | `dealtype` | Dropdown | `eCommerce`, `VA`, `HCP Drop-Ship`, `Demo Unit` (set from SKUs) |
| Deal | `va_station_id` | Single-line text | Station ID entered at checkout by `materna_admin` users |
| Company | `station` | Single-line text | VA Station Number; VA deals are linked to the company whose value matches |
| Contact, Company | `purchased_demo_unit` | Single checkbox | Set to true when an order contains the demo unit (`FG0330_D`) |

HubSpot Products must have SKUs (`hs_sku`) that match the WooCommerce SKUs, so line items link to them.

## Contact Properties

Standard HubSpot contact properties are used:
- email, firstname, lastname, phone, company
- address, city, state, zip, country

## How to Create Properties

1. Go to Settings > Properties in your HubSpot account
2. Select "Deal properties" 
3. Click "Create property"
4. Enter the property name and details above
5. Save the property

## Current Status

The plugin currently bypasses cart hash property searches to avoid 400 errors. Once you create the `cart_hash` property in HubSpot, you can:

1. Uncomment the search lines in `class-sync-manager.php`
2. Remove the temporary TODO comments
3. Enable full abandoned cart deduplication

This will prevent duplicate deals from being created for the same abandoned cart.