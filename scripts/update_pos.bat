@echo off
setlocal ENABLEEXTENSIONS ENABLEDELAYEDEXPANSION

echo ===============================
echo   POS UPDATE STARTED
echo ===============================

REM Go to Laravel project root (one level up from /scripts)
cd /d "%~dp0.."

if not exist artisan (
    echo ERROR: artisan file not found. Are you in Laravel root?
    pause
    exit /b 1
)

echo.
echo [1/6] Stashing local changes...
git stash
if errorlevel 1 goto :error

echo.
echo [2/6] Pulling latest code from main...
git pull origin main
if errorlevel 1 goto :error

echo.
echo [3/6] Clearing optimization cache...
php artisan optimize:clear
if errorlevel 1 goto :error

echo.
echo [4/6] Optimizing application...
php artisan optimize
if errorlevel 1 goto :error

echo.
echo [5/6] Caching config...
php artisan config:cache
php artisan queue:restart
if errorlevel 1 goto :error

echo.
echo [6/6] Syncronizing Database...
php artisan sync:schema ORDERS
php artisan sync:schema ORDER_DETAILS
php artisan sync:schema POS_ORDER_ADDITIONAL_DTL
php artisan sync:schema KITCHEN_ORDER_STATUS_LOGS
php artisan sync:schema SHIFT_SESSIONS
php artisan sync:schema RESTAURANTS
php artisan sync:schema TBL_SOFT_BRANCH
php artisan sync:schema TBL_SALE_ORDER_PARTNERS
php artisan sync:schema TBL_DEFI_BANK
php artisan sync:schema VENDORS
php artisan sync:schema ORDER_WHATSAPP_MSG_LOG
php artisan sync:schema TBL_POS_DISCOUNT_TYPES
php artisan sync:schema BUSINESS_SETTINGS
php artisan sync:schema USERS
php artisan sync:schema TBL_SALE_CUSTOMER
php artisan sync:schema EMPLOYEE_ROLES
php artisan sync:schema VENDOR_EMPLOYEES
php artisan sync:schema FOOD
php artisan sync:schema VARIATIONS
php artisan sync:schema VARIATION_OPTIONS
php artisan sync:schema PARTNER_VARIATION_OPTION
php artisan sync:schema ADD_ONS
php artisan sync:schema CATEGORIES
php artisan sync:schema OPTIONS_LIST
php artisan sync:schema FOOD_OPTION_ADDONS
php artisan sync:schema TRANSLATIONS
php artisan sync:schema ORDER_REQUESTS
php artisan sync:schema ORDER_REQUEST_DETAILS
php artisan sync:schema DRIVER_AVAILABILITY
php artisan sync:schema DRIVER_ORDER_LOGS
php artisan sync:schema DRIVER_AVAILABILITY_LOGS
php artisan sync:schema BRANCH_SYNC_STATE
php artisan sync:schema WHATSAPP_LOGS
if errorlevel 1 goto :error

echo.
echo ===============================
echo   POS UPDATE COMPLETED
echo ===============================
pause
exit /b 0

:error
echo.
echo ❌ UPDATE FAILED – check messages above
pause
exit /b 1
