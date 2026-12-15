// Shapes of the JSON the Laravel API returns. Keep in sync with app/Http/Resources.

export type Role = 'admin' | 'manager' | 'staff'

/** What the signed-in user may do (from the policies, see UserResource). */
export interface Abilities {
  manage_catalog: boolean
  manage_warehouses: boolean
  adjust_stock: boolean
  /** Warehouses where this user may adjust stock (staff: only where they work) */
  adjust_stock_warehouse_ids: number[]
  transfer_stock: boolean
  /** Warehouses this user may send stock from (staff: only where they work) */
  transfer_stock_from_warehouse_ids: number[]
  edit_reorder_settings: boolean
  /** Create, edit, send and cancel purchase orders; see reorder suggestions */
  manage_purchasing: boolean
  /** Record deliveries against purchase orders */
  receive_stock: boolean
  /** Place sales orders, mark them paid, fulfil them */
  place_orders: boolean
  /** Cancel and refund sales orders */
  cancel_orders: boolean
  /** Start, stop and change the speed of the order simulator */
  control_simulator: boolean
  /** Download sales and product reports as CSV */
  export_reports: boolean
}

export interface User {
  id: number
  name: string
  email: string
  role: Role
  role_label: string
  is_demo: boolean
  can: Abilities
}

/** Laravel API Resources wrap single objects in { data: ... } */
export interface Resource<T> {
  data: T
}

/** A Laravel paginator: one page of rows plus page info in `meta`. */
export interface Paginated<T> {
  data: T[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
    from: number | null
    to: number | null
  }
}

export type StockStatus = 'ok' | 'low' | 'critical' | 'out'

export type MovementType = 'receipt' | 'sale' | 'return' | 'adjustment' | 'transfer_in' | 'transfer_out'

export interface Ref {
  id: number
  name: string
}

export interface WarehouseRef {
  id: number
  code: string
  name?: string
  is_active?: boolean
}

export interface StockLevel {
  id: number
  product_id: number
  warehouse_id: number
  product?: { id: number; sku: string; name: string; category: string | null; is_active: boolean; cost_price: string; sell_price: string }
  warehouse?: WarehouseRef
  quantity: number
  reorder_point: number
  reorder_qty: number
  status: StockStatus
  updated_at: string
}

export interface Product {
  id: number
  sku: string
  name: string
  description: string | null
  category_id: number
  default_supplier_id: number | null
  category?: Ref
  supplier?: Ref | null
  /** Money is a string like "39.00" so it never picks up float rounding errors */
  cost_price: string
  sell_price: string
  is_active: boolean
  total_quantity?: number
  /** How many warehouses are at or below the reorder point (list only) */
  attention_count?: number
  stock?: StockLevel[]
  /** Only set in the "Deleted" view of the list */
  deleted_at: string | null
  created_at: string
  updated_at: string
}

export interface StockMovement {
  id: number
  type: MovementType
  quantity_change: number
  quantity_after: number
  unit_cost: string | null
  warehouse?: WarehouseRef
  /** Only on order and purchase order pages */
  product?: ProductRef
  user?: string | null
  /** Only in a product's history (on an order's page, the order itself is the reference) */
  reference?: { type: 'order' | 'purchase_order' | 'stock_transfer'; id: number; label: string | null } | null
  note: string | null
  created_at: string
}

export interface ProductRef {
  id: number
  sku: string
  name: string
}

export type PurchaseOrderStatus = 'draft' | 'ordered' | 'partially_received' | 'received' | 'cancelled'

export interface PurchaseOrderItem {
  id: number
  product: ProductRef
  quantity_ordered: number
  quantity_received: number
  unit_cost: string
}

export interface PurchaseOrder {
  id: number
  po_number: string
  status: PurchaseOrderStatus
  supplier?: { id: number; name: string; lead_time_days: number }
  warehouse?: { id: number; code: string; name: string }
  total: string
  /** Still waiting for goods after the expected date */
  is_overdue: boolean
  ordered_at: string | null
  /** A date only, "2026-12-01" */
  expected_at: string | null
  received_at: string | null
  cancelled_at: string | null
  created_by?: string | null
  /** List only */
  units_ordered?: number
  units_received?: number
  /** Detail only */
  items?: PurchaseOrderItem[]
  movements?: StockMovement[]
  created_at: string
}

/** One supplier + warehouse pair with everything that ran low there (GET /reorder-suggestions) */
export interface ReorderSuggestion {
  supplier: { id: number; name: string; lead_time_days: number }
  warehouse: { id: number; code: string }
  lines: {
    product: ProductRef
    quantity: number
    reorder_point: number
    suggested_quantity: number
    unit_cost: string
  }[]
  total: string
}

export type OrderStatus = 'pending' | 'paid' | 'fulfilled' | 'cancelled' | 'refunded'

export type SalesChannel = 'web' | 'marketplace' | 'pos'

export interface Customer {
  id: number
  name: string
  email: string
  city: string | null
}

export interface Order {
  id: number
  order_number: string
  status: OrderStatus
  channel: SalesChannel
  customer?: Customer
  warehouse?: { id: number; code: string }
  /** Detail only. A person's name, "Order simulator", or null for the seeded history */
  placed_by?: string | null
  subtotal: string
  shipping_fee: string
  total: string
  /** List only */
  units?: number
  /** Detail only */
  items?: { id: number; product: ProductRef; quantity: number; unit_price: string; unit_cost: string; line_total: string }[]
  gross_profit?: string
  movements?: StockMovement[]
  placed_at: string
  fulfilled_at: string | null
  cancelled_at: string | null
  refunded_at: string | null
  /** fulfilled_at + 30 days: the last moment a refund is allowed. Null until it ships. */
  refundable_until: string | null
}

export interface Category {
  id: number
  name: string
  slug: string
  parent_id: number | null
  parent?: string | null
  products_count?: number
}

export interface Supplier {
  id: number
  name: string
  contact_name: string | null
  email: string | null
  phone: string | null
  lead_time_days: number
  products_count?: number
  purchase_orders_count?: number
}

export interface Warehouse {
  id: number
  code: string
  name: string
  city: string
  address: string | null
  is_active: boolean
  summary?: {
    units: number
    skus_in_stock: number
    needs_attention: number
    stock_value: string
  }
}

export interface StockTransfer {
  id: number
  transfer_number: string
  status: 'pending' | 'completed' | 'cancelled'
  from?: WarehouseRef
  to?: WarehouseRef
  user?: string | null
  note: string | null
  items?: { product: { id: number; sku: string; name: string }; quantity: number }[]
  total_units?: number
  completed_at: string | null
  created_at: string
}
