# SipHappens Coffee — IM101 Database Triggers Project

A web-based coffee ordering system built with **PHP + MySQL (XAMPP)** that demonstrates the practical implementation of database triggers through real-world operations.

---

## 📋 Project Overview

SipHappens is a full-stack coffee shop ordering system with:
- User registration and authentication
- Product browsing with reviews and ratings
- Drink customization (toppings)
- Shopping cart with sliding sidebar
- Checkout with GCash QR code and Cash on Delivery
- User profiles with image upload
- User-to-user messaging

The primary goal of this project is to demonstrate **three database triggers** that execute automatically in response to `INSERT`, `UPDATE`, and `DELETE` operations.

---

## 🛠️ Technologies Used

| Layer | Technology |
|-------|-----------|
| Frontend | HTML5, CSS3, JavaScript (vanilla) |
| Backend | PHP 8+ |
| Database | MySQL / MariaDB (via XAMPP) |
| Icons | Font Awesome 6 |
| Fonts | Google Fonts (Poppins) |

---

## 🚀 Setup Instructions

### Prerequisites
- **XAMPP** (or WAMP/MAMP) installed on your computer
- A web browser (Chrome, Firefox, Edge)

### Step 1: Start XAMPP Services
1. Open **XAMPP Control Panel**
2. Click **Start** next to **Apache**
3. Click **Start** next to **MySQL**

### Step 2: Place project in htdocs
Copy the entire `IM101_Alngog_Jarnel_DatabaseTriggers` folder into:

### Step 3: Import the Database
1. Open your browser and go to: `http://localhost/phpmyadmin`
2. Click the **Import** tab at the top
3. Click **Choose File** and select `database.sql` from the project folder
4. Click **Go** at the bottom
5. You should see: *"Import has been successfully finished"*
6. On the left sidebar, you should see the database `siphappens_db` with 9 tables and 4 triggers.

### Step 4: Database Configuration
If your MySQL setup uses a password, edit `config/database.php`:

```php
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');         // ← change to your MySQL password if needed
define('DB_NAME', 'siphappens_db');