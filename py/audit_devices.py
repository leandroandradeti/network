import sqlite3

conn = sqlite3.connect('database/network_monitor.db')
cursor = conn.cursor()

# Contar por categoria
cursor.execute('SELECT category, COUNT(*) as count FROM devices GROUP BY category ORDER BY count DESC')
categories = cursor.fetchall()

print('\n📊 DISTRIBUIÇÃO POR CATEGORIA:')
print('='*50)
total = 0
for cat, count in categories:
    total += count
    print(f'{cat:30} {count:5} dispositivos')

print('='*50)
print(f'TOTAL: {total} dispositivos\n')

# Verificar plantas
cursor.execute('SELECT plant, COUNT(*) as count FROM devices WHERE plant IS NOT NULL GROUP BY plant ORDER BY plant')
plants = cursor.fetchall()

print('🏭 DISTRIBUIÇÃO POR PLANTA:')
print('='*50)
for plant, count in plants:
    print(f'{plant if plant else "SEM PLANTA":30} {count:5} dispositivos')

# Verificar localizações
cursor.execute('SELECT DISTINCT location FROM devices WHERE location IS NOT NULL AND location != "" ORDER BY location')
locations = cursor.fetchall()

print(f'\n🏢 LOCALIZAÇÕES ({len(locations)}):')
for i, loc in enumerate(locations, 1):
    print(f'  {i:2}. {loc[0]}')

conn.close()
