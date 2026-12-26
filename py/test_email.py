#!/usr/bin/env python3
"""
Script de teste para envio de emails
"""

import sys
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parent / 'backend'))

from email_manager import EmailManager

print("=" * 60)
print("🧪 Teste de Conexão SMTP")
print("=" * 60)

# Teste 1: Conectar ao servidor
print("\n1️⃣  Testando conexão com servidor SMTP...")
success, message = EmailManager.test_connection()

if success:
    print(f"✅ {message}")
else:
    print(f"❌ {message}")
    sys.exit(1)

# Teste 2: Enviar email de teste
print("\n2️⃣  Enviando email de teste...")

test_devices_data = {
    'total_devices': 115,
    'online': 111,
    'offline': 4,
    'percentage_online': 96.52
}

test_offline = [
    {'device_name': 'Router-Demo', 'device_ip': '127.0.0.1', 'category': 'Router', 'current_status': 'offline'},
    {'device_name': 'Printer-Demo', 'device_ip': '127.0.0.2', 'category': 'Printer', 'current_status': 'offline'},
]

success, message = EmailManager.send_daily_report('operator@example.test', test_devices_data, test_offline)

if success:
    print(f"✅ {message}")
else:
    print(f"❌ {message}")

print("\n" + "=" * 60)
