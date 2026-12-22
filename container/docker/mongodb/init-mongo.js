// MongoDB Initialization Script
// This script runs only when the MongoDB container initializes a fresh data directory.

const appUsername = process.env.MONGODB_USERNAME;
const appPassword = process.env.MONGODB_PASSWORD;

if (!appUsername || !appPassword) {
  throw new Error('MONGODB_USERNAME and MONGODB_PASSWORD are required');
}

db = db.getSiblingDB('inventory_system');

// Create the least-privilege application user. No fallback or default password is allowed.
db.createUser({
  user: appUsername,
  pwd: appPassword,
  roles: [
    {
      role: 'readWrite',
      db: 'inventory_system'
    }
  ]
});

// Create indexes for the collections used by the application. Tenant-scoped unique
// indexes preserve organization isolation while still enforcing per-tenant numbering rules.
db.users.createIndex({ username: 1 }, { unique: true });
db.users.createIndex({ email: 1 }, { unique: true, partialFilterExpression: { email: { $type: 'string' } } });
db.users.createIndex({ tenant_id: 1 });

db.inventory.createIndex({ tenant_id: 1, name: 1 });
db.inventory.createIndex({ tenant_id: 1, barcode: 1 });
db.inventory.createIndex({ tenant_id: 1, date_added: -1 });

db.invoices.createIndex({ tenant_id: 1, invoice_number: 1 }, { unique: true });
db.invoices.createIndex({ tenant_id: 1, date: -1 });
db.orders.createIndex({ tenant_id: 1, order_number: 1 });
db.orders.createIndex({ tenant_id: 1, date: -1 });
db.quotations.createIndex({ tenant_id: 1, quote_number: 1 });
db.quotations.createIndex({ tenant_id: 1, date: -1 });
db.shipments.createIndex({ tenant_id: 1, shipment_number: 1 });
db.projects.createIndex({ tenant_id: 1, created_at: -1 });

db.journal_entries.createIndex({ tenant_id: 1, entry_number: 1 }, { unique: true });
db.journal_entries.createIndex({ tenant_id: 1, entry_date: -1 });
db.chart_of_accounts.createIndex({ tenant_id: 1, account_code: 1 }, { unique: true });
db.bir_forms.createIndex({ tenant_id: 1, created_at: -1 });
db.fda_products.createIndex({ tenant_id: 1, expiry: 1 });
db.payments.createIndex({ tenant_id: 1, payment_date: -1 });
db.invites.createIndex({ token: 1 }, { unique: true });
db.invites.createIndex({ tenant_id: 1, inviter_id: 1, created_at: -1 });
db.document_counters.createIndex({ tenant_id: 1, sequence_key: 1 });
db.conversations.createIndex({ tenant_id: 1, team_id: 1, channel: 1, created_at: -1 });

db.notifications.createIndex({ user_id: 1, created_at: -1 });
db.notifications.createIndex({ user_id: 1, read: 1, created_at: -1 });
db.user_sessions.createIndex({ session_id: 1 }, { unique: true });
db.user_sessions.createIndex({ user_id: 1, last_activity: -1 });
db.rate_limits.createIndex({ expires_at: 1 }, { expireAfterSeconds: 0 });

print('MongoDB initialization completed successfully.');
print('Created least-privilege application user and tenant-scoped indexes.');
print('No default application administrator was created; complete first-run setup in the application.');
