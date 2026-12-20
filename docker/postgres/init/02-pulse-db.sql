-- Idempotent dev bootstrap for the dedicated Laravel Pulse database (agelto_pulse).
SELECT 'CREATE DATABASE agelto_pulse' WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'agelto_pulse')\gexec
