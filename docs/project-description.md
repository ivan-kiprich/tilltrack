# Simple Inventory & Sales Tracker Web App

I run a small mobile accessories shop (chargers, cables, covers, earphones, etc.) with around 200 products. Right now I track my stock in a notebook and an Excel sheet, and it's a mess. I often find out a product is out of stock only when a customer asks for it, and at the end of the day I have no clear idea how much I actually sold or earned.

## What I need:

Sales inventory system for tracking and monitoring daily revenue and stock counts. 

### Product management:

Add, edit, and delete products (name, category, purchase price, selling price, quantity)
Search products by name or category
Import my existing products from an Excel/CSV file

### Sales recording:

A quick "New Sale" screen where I select products and quantities
Stock should automatically decrease when a sale is recorded
Show the total amount for each sale

### Alerts and reports:

Highlight products that are running low (for example, less than 5 left)
A simple dashboard showing today's total sales, total profit, and the top-selling products
View sales history filtered by date

### Access:
Login for me (owner) and one staff member
Staff can record sales but should not see profit or edit prices

### Tech preferences:
Laravel
Filament
MySQL 
Spatie laravel permission 
spatie laravel activity log
spatie/simple-excel
laraveldaily/filacheck

It should work well on both laptop and mobile browser, since I'll mostly use it at the counter on my phone.
