# Demo: "What needs attention in my store?"

A recorded session of an AI agent answering that question through MCP. The store offered it ten abilities; it picked the two Store Pulse ones on its own. Nothing below is edited except where a note says a result is shortened.

## Setup

| | |
|---|---|
| Recorded | 16 December 2026 |
| Agent | Claude Code 2.1.337 in non-interactive mode, model `claude-sonnet-5-5` |
| Store | The demo store from [Development](../README.md#development): WordPress 7.0.9, WooCommerce 11.3.2, MCP Adapter 0.7.3, Store Pulse 0.1.0 |
| Acting as | An administrator, through an application password |

The agent was given the same server URL and `Authorization` header as in the README's [Connecting an MCP client](../README.md#connecting-an-mcp-client) section, in a config file, and was allowed to use the three MCP Adapter tools and nothing else:

```bash
claude -p "What needs attention in my store?" \
  --mcp-config mcp.json --strict-mcp-config \
  --allowedTools "mcp__my-store__mcp-adapter-discover-abilities,mcp__my-store__mcp-adapter-get-ability-info,mcp__my-store__mcp-adapter-execute-ability" \
  --model sonnet
```

`mcp.json`:

```json
{
  "mcpServers": {
    "my-store": {
      "type": "http",
      "url": "http://localhost:8888/wp-json/mcp/mcp-adapter-default-server",
      "headers": { "Authorization": "Basic ..." }
    }
  }
}
```

## What the agent did

It made three MCP calls.

### 1. Discover abilities

Tool: `mcp-adapter-discover-abilities`, no arguments.

The store answered with 10 abilities. Names only, descriptions left out here:

```
woocommerce/orders-query
woocommerce/order-add-note
woocommerce/order-notes-query
woocommerce/order-update-status
woocommerce/products-query
woocommerce/product-create
woocommerce/product-delete
woocommerce/product-update
store-pulse/stuck-orders
store-pulse/stock-forecast
```

The agent then said:

> Two read-only abilities fit. I'll run both.

### 2. Run `store-pulse/stuck-orders`

Tool: `mcp-adapter-execute-ability`

```json
{
  "ability_name": "store-pulse/stuck-orders",
  "parameters": {}
}
```

Result:

```json
{
  "success": true,
  "data": {
    "orders": [
      {
        "id": 24,
        "number": "24",
        "status": "on-hold",
        "total": "129.00",
        "currency": "USD",
        "payment_method_title": "Direct bank transfer",
        "last_modified_gmt": "2026-12-13T22:08:51Z",
        "hours_since_update": 60,
        "edit_url": "http://localhost:8888/wp-admin/admin.php?page=wc-orders&action=edit&id=24"
      },
      {
        "id": 25,
        "number": "25",
        "status": "pending",
        "total": "49.50",
        "currency": "USD",
        "payment_method_title": "Direct bank transfer",
        "last_modified_gmt": "2026-12-14T18:08:51Z",
        "hours_since_update": 40,
        "edit_url": "http://localhost:8888/wp-admin/admin.php?page=wc-orders&action=edit&id=25"
      }
    ],
    "total_matching": 2
  }
}
```

### 3. Run `store-pulse/stock-forecast`

Tool: `mcp-adapter-execute-ability`

```json
{
  "ability_name": "store-pulse/stock-forecast",
  "parameters": {}
}
```

Result:

```json
{
  "success": true,
  "data": {
    "products": [
      {
        "product_id": 31,
        "parent_id": 0,
        "sku": "SP-FILTERS",
        "name": "Paper filters (100 pack)",
        "stock_quantity": 0,
        "avg_daily_sales": 0.5,
        "days_left": 0,
        "edit_url": "http://localhost:8888/wp-admin/post.php?post=31&action=edit"
      },
      {
        "product_id": 36,
        "parent_id": 35,
        "sku": "SP-HOODIE-L",
        "name": "Store Pulse hoodie - Large",
        "stock_quantity": 6,
        "avg_daily_sales": 1.5,
        "days_left": 4,
        "edit_url": "http://localhost:8888/wp-admin/post.php?post=35&action=edit"
      },
      {
        "product_id": 28,
        "parent_id": 0,
        "sku": "SP-ESPRESSO",
        "name": "Espresso blend 1kg",
        "stock_quantity": 20,
        "avg_daily_sales": 2,
        "days_left": 10,
        "edit_url": "http://localhost:8888/wp-admin/post.php?post=28&action=edit"
      }
    ],
    "total_matching": 3
  }
}
```

## The agent's answer

Word for word. The links point at the local demo store, so they will not open for you.

> Two things need attention: some stuck orders and some products running low on stock.
>
> ## Stuck orders (2)
> | Order | Status | Total | Payment | Idle |
> |---|---|---|---|---|
> | [#24](http://localhost:8888/wp-admin/admin.php?page=wc-orders&action=edit&id=24) | On hold | $129.00 | Bank transfer | 60 hours |
> | [#25](http://localhost:8888/wp-admin/admin.php?page=wc-orders&action=edit&id=25) | Pending payment | $49.50 | Bank transfer | 40 hours |
>
> Both are bank transfers. They're probably waiting for a payment to arrive. Check whether the money has landed, then mark them paid or cancel them.
>
> ## Stock running out (3)
> | Product | Stock | Sales per day | Days left |
> |---|---|---|---|
> | [Paper filters (100 pack)](http://localhost:8888/wp-admin/post.php?post=31&action=edit), SP-FILTERS | **0** | 0.5 | **Out of stock now** |
> | [Store Pulse hoodie, Large](http://localhost:8888/wp-admin/post.php?post=35&action=edit), SP-HOODIE-L | 6 | 1.5 | ~4 days |
> | [Espresso blend 1kg](http://localhost:8888/wp-admin/post.php?post=28&action=edit), SP-ESPRESSO | 20 | 2 | ~10 days |
>
> ## Suggested order
> 1. Restock the paper filters. You've already run out, and it was selling about 0.5 a day.
> 2. Reorder the Large hoodie. At the current rate it's gone before the weekend.
> 3. Chase the two bank-transfer orders. #24 has been idle longest.
> 4. Plan an espresso reorder. You have about 10 days, so it isn't urgent.
>
> Two limits on this data. The forecast skips products with no sales in the last 30 days, and it doesn't subtract refunds. Also, "idle" time resets whenever an order is edited. I can look at either order's notes, or change an order's status, if you want.
