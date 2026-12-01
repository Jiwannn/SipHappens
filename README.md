# SipHappens Coffee

A database-driven online coffee ordering system with a social media feed, built with PHP and MySQL for the WS101 Final Project at Holy Cross of Davao College.

---

## Team Members

- Alngog, Jarnel Jay
- Escobar, Kurt Roy
- Paglinawan, Viandre
- Rebote, Jeff Daren
- Vergara, Kenn Dominic

**Course:** WS101 — Web Systems and Technologies
**Instructor:** John Mari R. Giducos

---

## Project Description

SipHappens is a full-featured online coffee shop with a built-in social network. Customers can browse the menu, customize drinks with toppings, place orders with Cash on Delivery or GCash, track order status with real-time navbar notifications, leave reviews, post photos to a "For You Page" (FYP), like and comment on posts, and message other users.

Administrators have a dedicated dashboard to manage orders, products, users, and monitor revenue.

The system was built to demonstrate every skill covered in WS101: PHP programming, form handling, MySQL relationships, CRUD operations, server-side validation, authentication, role-based access control, and security best practices.

---

## Features

### Customer Features
- Register and log in with password hashing
- Browse the menu by category (Hot, Cold, Frappe)
- View detailed product pages with reviews
- Customize drinks with toppings (extra espresso, oat milk, etc.)
- Add items to a session-based cart
- Checkout with Cash on Delivery or GCash QR
- Track order status (pending → processing → delivered)
- **Real-time Notification Bell:** Dropdown alerts when an admin updates order status
- Edit profile with image upload
- Leave star ratings and written reviews
- **For You Page (FYP):** Upload images with captions like a social feed
- **Social Interactions:** Like posts, like comments, and reply to comments
- **Messaging System:** Search for users to start new chats and reply instantly

### Admin Features
- Separate admin dashboard with statistics
- View and manage all orders (accept / cancel / deliver)
- Restock inventory automatically when orders are cancelled
- Add, edit, hide, and delete products with image upload
- Manage user accounts and roles
- View sales revenue and recent activity
- Protected by role-based authorization (customers can't access admin pages)

### Security Features
- Passwords hashed with `password_hash()` (bcrypt)
- Login verified with `password_verify()`
- CSRF tokens on every form
- Prepared statements for all SQL queries (SQL injection prevention)
- `htmlspecialchars()` on all user-generated output (XSS prevention)
- Session regeneration on login and register
- Full session destruction on logout with cookie clearing
- Row-level locking (`FOR UPDATE`) at checkout to prevent race conditions
- Admin-only pages guarded by `requireAdmin()`
- Admin invite codes hashed in database and verified with `password_verify()`
- Brute-force protection: 5-second cooldown between admin code attempts
- Central config file for all database credentials
- Image upload validation (MIME type, size limits, and `getimagesize()` check)

---

## Database Design

### Tables (14 total)

| Table | Purpose |
|---|---|
| `users` | Customer and admin accounts with role column |
| `products` | Coffee products with stock and image |
| `orders` | Customer orders with status and delivery address |
| `order_items` | Line items in each order (one-to-many with orders) |
| `toppings` | Customization options with prices |
| `reviews` | Product ratings and review text |
| `messages` | Direct messages between users |
| `admin_codes` | One-time invite codes for admin registration |
| `activity_log` | Registration audit trail |
| `archived_orders` | Deleted orders preserved for audit |
| `posts` | FYP images and captions |
| `post_reactions` | Likes on FYP posts |
| `post_comments` | Comments and nested replies on posts |
| `comment_reactions` | Likes on specific comments |

### Relationships
- `orders.user_id` → `users.user_id` (many-to-one)
- `order_items.order_id` → `orders.order_id` (many-to-one)
- `order_items.product_id` → `products.product_id` (many-to-one)
- `reviews.product_id` → `products.product_id` (many-to-one)
- `messages.sender_id` / `receiver_id` → `users.user_id` (many-to-one)
- `posts.user_id` → `users.user_id` (many-to-one)
- `post_comments.post_id` → `posts.post_id` (many-to-one)
- `post_comments.parent_id` → `post_comments.comment_id` (self-referencing for replies)

### Triggers
- `trg_archive_deleted_order` — archives any order before it is deleted
- `trg_product_price_history` — logs any price change into `price_history`
- `trg_update_product_rating_insert` / `_update` — auto-recalculates average rating and total reviews
- `trg_user_registration_log` — logs every new user registration

---

## Setup Instructions

### Requirements
- XAMPP (or WAMP/MAMP) with PHP 8.0+ and MySQL/MariaDB 10.4+
- Modern browser (Chrome, Firefox, Edge)
- Approximately 30 MB of disk space

### Installation Steps

1. **Install XAMPP**
   Download from [apachefriends.org](https://www.apachefriends.org/). Install to `C:\xampp\`.

2. **Start Apache and MySQL**
   Open the XAMPP Control Panel and click **Start** on both.

3. **Copy project folder**
   Place the `siphappens` folder inside `C:\xampp\htdocs\`.

4. **Import the database**
   - Open [http://localhost/phpmyadmin](http://localhost/phpmyadmin)
   - Click **New** on the left sidebar
   - Database name: `siphappens_db`, collation: `utf8mb4_general_ci`
   - Click **Create**
   - Click the **Import** tab
   - Choose `database/siphappens_db.sql`
   - Click **Go**

5. **Verify database connection**
   Open `config/database.php`. The defaults should match your XAMPP install.

6. **Set folder permissions** (Linux/Mac only)
   ```bash
   chmod -R 755 logs/
   chmod -R 755 assets/