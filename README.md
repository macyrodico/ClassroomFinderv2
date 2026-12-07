# Classroom Finder (v3: verification, bookings by date, real room list)

## Setup (XAMPP)
1. Copy this folder to `htdocs/classroom-finder`.
2. Start Apache and MySQL, then import `schema.sql` in phpMyAdmin.
   **This drops and recreates all tables, so it erases existing data.**
3. Open http://localhost/classroom-finder/

## Default admin
`admin@pup.edu.ph` / `Admin@12345`  — change this password right away.
To set a new one, run `php -r "echo password_hash('YourNewPassword', PASSWORD_DEFAULT);"`
and paste the result into `users.password_hash` for that row in phpMyAdmin.

## Roles
| Module                          | Student Leader | Class Officer | Faculty | Admin |
|---------------------------------|:-:|:-:|:-:|:-:|
| Room dashboard + check-in (own) | yes | yes | yes | yes |
| Reserve: org meeting (needs approval doc) | yes | | | yes (doc optional) |
| Reserve: class use (no doc)     | | yes | | yes |
| Equipment borrowing / return (own) | yes | yes | yes | yes |
| CSV schedule seeding            | | | yes | yes |
| User management, view IDs       | | | | yes |

## Account verification
Every new account (student leader, class officer, faculty) uploads an ID or certificate (JPG/PNG/PDF)
and starts as **pending**. The admin opens the document under *Account Verification & Users*,
then **Verify**s or **Reject**s it. Only verified accounts can log in.

Faculty/admin can also check in to CSV class schedules and return anyone's equipment.

## How room status works
Nothing is stored. On every dashboard load the server looks at today's schedules and the
current time (Asia/Manila):
Checked-In > Reserved > Scheduled > Vacant (the highest one covering "now" wins).
A reservation that is not checked in within 15 minutes of its start is released automatically.
Check-in opens 15 minutes before the start time. Settings: `config/room_logic.php`.

## Seeing what is booked
- Dashboard tiles are grouped by floor (and Chemistry Lab) and list every booking for today.
  Tick *Show only rooms that are not vacant* to hide free rooms.
- *Room Bookings by Date* shows every booking on any date, for all rooms or one room.
- The reservation form shows what is already booked for the chosen room + date before you submit.
- The server still blocks overlapping bookings, so double booking is impossible even if two people submit at once.
