import sqlite3

conn = sqlite3.connect('database/network_monitor.db')
cursor = conn.cursor()

# Contar total e habilitados
cursor.execute('SELECT COUNT(*), SUM(enabled) FROM devices')
total, enabled = cursor.fetchone()

# Verificar NAPs específicos
cursor.execute('SELECT device_name, device_ip, enabled FROM devices WHERE device_name IN ("NAP01", "NAP02", "NAP03")')
naps = cursor.fetchall()

print(f'\n📊 RESUMO DO BANCO DE DADOS:')
print(f'Total de dispositivos: {total}')
print(f'Dispositivos habilitados: {enabled}')
print(f'Dispositivos desabilitados: {total - enabled}')
print(f'\n🔍 STATUS DOS NAPs:')
for name, ip, enabled_status in naps:
    status = '✅ ATIVO' if enabled_status else '🚫 OCULTO'
    print(f'{name:10} ({ip:20}) {status}')

conn.close()
