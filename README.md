# SipHappens Coffee — IM101 Database Triggers Project

A web-based coffee ordering system built with **PHP and MySQL (XAMPP)** that demonstrates the practical implementation of database triggers through real-world operations.

## Project Overview

SipHappens is a coffee shop ordering system featuring:

- User registration and authentication
- Product browsing with reviews and ratings
- Drink customization with toppings
- Shopping cart with sliding sidebar
- Checkout with GCash QR code and Cash on Delivery
- User profiles with image uploads
- User-to-user messaging

The primary goal of this project is to demonstrate database triggers that automatically execute in response to database operations such as `INSERT`, `UPDATE`, and `DELETE`.

## Technologies Used

| Layer | Technology |
|---|---|
| Frontend | HTML5, CSS3, JavaScript |
| Backend | PHP 8+ |
| Database | MySQL / MariaDB |
| Local Server | XAMPP |
| Icons | Font Awesome 6 |
| Fonts | Google Fonts (Poppins) |

## Setup Instructions

### Prerequisites

- XAMPP installed
- Web browser (Chrome, Firefox, or Edge)

### Step 1: Start XAMPP

1. Open the XAMPP Control Panel.
2. Start Apache.
3. Start MySQL.

### Step 2: Place the Project in htdocs

1. Copy the entire project folder into your XAMPP `htdocs` directory.
2. Make sure the project folder contains the PHP files, `database.sql`, and the necessary assets.

Example location:

`C:\xampp\htdocs\SipHappens`

### Step 3: Import the Database

1. Open your browser and visit `http://localhost/phpmyadmin`.
2. Select the **Import** tab.
3. Click **Choose File** and select the project's `database.sql` file.
4. Click **Import** or **Go** to execute the SQL file.
5. Verify that the `siphappens_db` database has been created successfully.

### Step 4: Configure the Database Connection

If your MySQL installation uses a password, open `config/database.php` and update the database credentials to match your local setup.

Default XAMPP configuration:

- Host: `localhost`
- Username: `root`
- Password: empty (default XAMPP configuration)
- Database: `siphappens_db`

### Step 5: Open the Website

Open your browser and visit:

`http://localhost/SipHappens/`

You can now register an account and explore the coffee ordering system.

## Database Triggers

This project demonstrates the use of database triggers to automate database operations in response to changes in table records.

The triggers are included in the project's SQL file and should be created when the database is imported.

## Project Notes

- This project is intended for academic purposes and local development using XAMPP.
- Make sure Apache and MySQL are running before accessing the website.
- Database credentials may need to be adjusted depending on your local MySQL configuration.
