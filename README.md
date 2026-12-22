# Sri Mandoth Jewellers — Hostinger Sync Backend & Management Dashboard

This folder is ready to push to GitHub and deploy directly to **Hostinger Shared Web Hosting (PHP 8+ & MySQL)**.

## Deployment Steps on Hostinger

1. **Create a MySQL Database in Hostinger hPanel**
   - Go to **Databases → Management** and create a new MySQL database + user.
   - Open **phpMyAdmin** for that database and import `schema.sql`.

2. **Deploy this folder from GitHub to Hostinger**
   - Push the `backend/` folder as a GitHub repository.
   - In Hostinger hPanel → **Advanced → Git**, connect your repository and deploy into `public_html` (or a subdomain like `orders.yourdomain.com`).
   - Make sure **SSL (HTTPS)** is enabled for the domain.

3. **Create `config.php` on Hostinger**
   - In Hostinger File Manager, copy `config.example.php` to `config.php`.
   - Fill in `db_host`, `db_name`, `db_user`, `db_pass`, a strong random `api_key`, and your `admin_username` / `admin_password`.
   - *(Never commit `config.php` to GitHub — it is already listed in `.gitignore`.)*

4. **Seed the 219 Products (one-time)**
   - Visit `https://your-domain.com/seed_products.php?api_key=YOUR_API_KEY` once in your browser (or run `php seed_products.php` over SSH).

5. **Connect the Android App**
   - Open the Android app → **Catalog → Cloud sync** tab.
   - Enter:
     - **Server URL:** `https://your-domain.com`
     - **API Key:** the `api_key` from `config.php`
     - **Employee Name:** e.g. `Rahul`
     - **Device Code:** short unique prefix per phone (e.g. `A`, `B`, `RK`) so offline serial order numbers (`SO-A-0001`, `SO-B-0001`) never collide.
   - Tap **Test connection**, then **Sync now**.
   - From then on, employees can create orders completely offline and they will sync automatically in the background whenever internet is available.

6. **Management Dashboard**
   - Open `https://your-domain.com/` in any browser and sign in with `admin_username` / `admin_password` to view, filter, export, or delete synced orders and manage product weights.
