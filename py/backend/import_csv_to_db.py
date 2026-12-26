#!/usr/bin/env python3
"""
Script para normalizar CSVs e importar para SQLite
Suporta múltiplas codificações e delimitadores
"""

import sqlite3
import csv
import os
import sys
from pathlib import Path
from datetime import datetime
import chardet

# Configuração de mapeamento entre arquivos CSV e categorias
CSV_CONFIG = {
    'ACCESS POINTS.CSV': {
        'category': 'Access Point',
        'key_fields': ['Name', 'IP'],
        'encoding': None  # Será detectado automaticamente
    },
    'SERVERS.CSV': {
        'category': 'Server',
        'key_fields': ['Server', 'IP'],
        'encoding': None
    },
    'CAMERAS.csv': {
        'category': 'Camera',
        'key_fields': ['DEVICE', 'IP'],
        'encoding': None
    },
    'CFTV.CSV': {
        'category': 'CFTV',
        'key_fields': ['Modelo', 'IP (eth1)', 'IP (eth2)'],
        'encoding': None
    },
    'CONTROL ID.CSV': {
        'category': 'Control ID',
        'key_fields': ['Modelo', 'IP'],
        'encoding': None
    },
    'FIREWALL.CSV': {
        'category': 'Firewall',
        'key_fields': ['Model', 'IP'],
        'encoding': None
    },
    'PRINTERS.CSV': {
        'category': 'Printer',
        'key_fields': ['Modelo', 'Fabricante', 'IP'],
        'encoding': None
    },
    'SWITCHES-PLANT-1.CSV': {
        'category': 'Switch Plant 1',
        'key_fields': ['Hostname', 'IP'],
        'encoding': None
    },
    'SWITCHES-PLANT-2.CSV': {
        'category': 'Switch Plant 2',
        'key_fields': ['Hostname', 'IP'],
        'encoding': None
    },
    'SYSTEMS.CSV': {
        'category': 'System',
        'key_fields': ['Nome Sistema', 'IP'],
        'encoding': None
    }
}

def detect_encoding(filepath):
    """Detecta a codificação do arquivo"""
    with open(filepath, 'rb') as f:
        result = chardet.detect(f.read())
    return result['encoding'] or 'utf-8'

def read_csv_with_encoding(filepath):
    """Lê CSV detectando automaticamente a codificação"""
    encoding = detect_encoding(filepath)
    print(f"  Detectado encoding: {encoding}")
    
    try:
        with open(filepath, 'r', encoding=encoding) as f:
            # Detectar delimitador
            sample = f.read(1024)
            f.seek(0)
            try:
                dialect = csv.Sniffer().sniff(sample, delimiters=';,\t')
            except csv.Error:
                # Se não conseguir detectar, tenta com ; primeiro, depois ,
                print(f"  ⚠️  Não conseguiu detectar delimitador, usando ';'")
                dialect = csv.excel
                dialect.delimiter = ';'
            
            f.seek(0)
            reader = csv.DictReader(f, dialect=dialect)
            rows = list(reader)
        return rows
    except Exception as e:
        print(f"  Erro ao ler {filepath}: {e}")
        return []

def normalize_ip(ip_str):
    """Normaliza endereço IP - remove espaços, caracteres inválidos"""
    if not ip_str:
        return None
    
    # Remove espaços em branco, tabulações, quebras de linha
    ip = ip_str.strip()
    ip = ''.join(ip.split())
    
    # Remove caracteres especiais/lixo
    ip = ip.encode('utf-8', 'ignore').decode('utf-8')
    
    # Valida formato básico (deve ter 3 pontos)
    if ip.count('.') != 3:
        return None
    
    # Valida que começa com 192.168 (rede local)
    if not (ip.startswith('127.') or ip.startswith('192.0.2.') or ip.startswith('198.51.100.') or ip.startswith('203.0.113.') or ip.startswith('::1')):
        return None
    
    return ip

def normalize_hostname(name_str):
    """Normaliza nome/hostname do dispositivo - remove duplicatas e espaços"""
    if not name_str:
        return None
    
    # Remove espaços, tabulações, quebras de linha
    name = name_str.strip()
    name = ' '.join(name.split())  # Remove espaços múltiplos
    
    # Remove caracteres de controle
    name = name.encode('utf-8', 'ignore').decode('utf-8')
    
    # Remove parênteses/colchetes extras
    name = name.replace('()', '').replace('[]', '').strip()
    
    # Limita tamanho
    if len(name) > 100:
        name = name[:100]
    
    return name if name else None

def normalize_serial(serial_str):
    """Normaliza número serial - remove espaços e caracteres inválidos"""
    if not serial_str:
        return None
    
    # Remove espaços
    serial = serial_str.strip()
    serial = ''.join(serial.split())
    
    # Remove caracteres de controle
    serial = serial.encode('utf-8', 'ignore').decode('utf-8')
    
    # Remove caracteres especiais questionáveis
    serial = ''.join(c for c in serial if c.isalnum() or c in '-_.')
    
    # Limita tamanho
    if len(serial) > 50:
        serial = serial[:50]
    
    return serial if serial else None

def normalize_device_data(row, category, key_fields):
    """Normaliza dados do dispositivo com melhor tratamento de duplicatas"""
    # Procurar pelo nome do dispositivo (hostname/name)
    name_fields = ['Name', 'Server', 'DEVICE', 'Device', 'Printer', 'Hostname', 'System', 'Model', 
                   'Modelo', 'Fabricante', 'NVD', 'Nome Sistema', 'name', 'device']
    device_name = None
    for field in name_fields:
        if field in row and row[field]:
            device_name = normalize_hostname(row[field])
            if device_name:
                break
    
    # Procurar pelo IP - CAMPO CRÍTICO (não pode ser duplicado)
    # Tenta em múltiplas colunas possíveis
    ip_fields = ['IP', 'ip', 'IPAddress', 'IP Address', 'IP (eth1)', 'IP (eth2)']
    device_ip = None
    for field in ip_fields:
        if field in row and row[field]:
            device_ip = normalize_ip(row[field])
            if device_ip:
                break
    
    # Se não encontrou IP ou nome válido, ignora
    if not device_name or not device_ip:
        return None
    
    # Extrair dados adicionais úteis
    location = None
    location_fields = ['Location', 'LOCAL', 'Localização', 'LOCATION/PLANT', 'Setor', 'location']
    for field in location_fields:
        if field in row and row[field]:
            location = normalize_hostname(row[field])
            break
    
    plant = None
    plant_fields = ['Plant', 'Planta', 'plant']
    for field in plant_fields:
        if field in row and row[field]:
            plant_value = normalize_hostname(row[field])
            # Só adiciona se for diferente da location
            if plant_value and plant_value != location:
                plant = plant_value
            break
    
    # MAC Address
    mac_address = None
    mac_fields = ['MAC Address', 'MAC', 'mac', 'MAC_Address']
    for field in mac_fields:
        if field in row and row[field]:
            mac = row[field].strip().upper()
            mac = ''.join(c for c in mac if c.isalnum() or c == ':')
            if len(mac) >= 12:
                mac_address = mac
            break
    
    # Serial Number - IMPORTANTE para evitar duplicatas
    serial = None
    serial_fields = ['Serial', 'Serial Number', 'serial', 'SerialNumber', 'Serial#']
    for field in serial_fields:
        if field in row and row[field]:
            serial = normalize_serial(row[field])
            if serial:
                break
    
    return {
        'device_name': device_name,
        'device_ip': device_ip,
        'category': category,
        'location': location,
        'plant': plant,
        'mac_address': mac_address,
        'serial': serial,
        'status': 'unknown',
        'last_check': datetime.now().isoformat(),
        'response_time': None
    }

def create_database(db_path):
    """Cria estrutura do banco de dados"""
    conn = sqlite3.connect(db_path)
    cursor = conn.cursor()
    
    # Tabela de dispositivos
    cursor.execute('''
        CREATE TABLE IF NOT EXISTS devices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            device_name TEXT NOT NULL,
            device_ip TEXT NOT NULL UNIQUE,
            category TEXT NOT NULL,
            location TEXT,
            plant TEXT,
            mac_address TEXT,
            serial TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ''')
    
    # Tabela de histórico de status
    cursor.execute('''
        CREATE TABLE IF NOT EXISTS status_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            device_ip TEXT NOT NULL,
            status TEXT NOT NULL,
            response_time FLOAT,
            checked_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(device_ip) REFERENCES devices(device_ip)
        )
    ''')
    
    # Índices para melhor performance
    cursor.execute('CREATE INDEX IF NOT EXISTS idx_device_ip ON devices(device_ip)')
    cursor.execute('CREATE INDEX IF NOT EXISTS idx_category ON devices(category)')
    cursor.execute('CREATE INDEX IF NOT EXISTS idx_status_device_ip ON status_history(device_ip)')
    cursor.execute('CREATE INDEX IF NOT EXISTS idx_status_checked_at ON status_history(checked_at)')
    
    conn.commit()
    return conn

def import_csv_to_db(csv_path, db_path):
    """Importa dados dos CSVs para o banco de dados com detecção de duplicatas"""
    conn = create_database(db_path)
    cursor = conn.cursor()
    
    csv_dir = Path(csv_path)
    
    total_imported = 0
    skipped = 0
    duplicates = 0
    invalid_data = 0
    imported_ips = set()  # Track IPs para detectar duplicatas
    
    for filename, config in CSV_CONFIG.items():
        filepath = csv_dir / filename
        
        if not filepath.exists():
            print(f"⚠️  Arquivo não encontrado: {filename}")
            continue
        
        print(f"\n📁 Processando: {filename}")
        
        # Ler CSV
        rows = read_csv_with_encoding(filepath)
        print(f"  Total de linhas: {len(rows)}")
        
        imported_count = 0
        duplicates_in_file = 0
        
        # Normalizar nomes de colunas (remover espaços extras)
        if rows:
            normalized_rows = []
            for row in rows:
                normalized_row = {key.strip(): value for key, value in row.items()}
                normalized_rows.append(normalized_row)
            rows = normalized_rows
        
        for row_idx, row in enumerate(rows):
            # Normalizar dados
            device_data = normalize_device_data(row, config['category'], config['key_fields'])
            
            if not device_data:
                invalid_data += 1
                continue
            
            device_ip = device_data['device_ip']
            device_name = device_data['device_name']
            
            # Verificar duplicata por IP
            if device_ip in imported_ips:
                print(f"    ⚠️  IP duplicado: {device_ip} ({device_name}) - linha {row_idx + 1}")
                duplicates_in_file += 1
                duplicates += 1
                continue
            
            # Inserir no banco
            try:
                cursor.execute('''
                    INSERT OR IGNORE INTO devices 
                    (device_name, device_ip, category, location, plant, mac_address, serial)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ''', (
                    device_data['device_name'],
                    device_data['device_ip'],
                    device_data['category'],
                    device_data['location'],
                    device_data['plant'],
                    device_data['mac_address'],
                    device_data['serial']
                ))
                
                # Inserir registro inicial de status
                cursor.execute('''
                    INSERT INTO status_history (device_ip, status)
                    VALUES (?, ?)
                ''', (device_data['device_ip'], 'unknown'))
                
                imported_ips.add(device_ip)
                imported_count += 1
                
            except sqlite3.IntegrityError as e:
                print(f"    ⚠️  Erro de integridade: {device_ip} - {e}")
                duplicates_in_file += 1
                duplicates += 1
            except Exception as e:
                print(f"    ❌ Erro ao processar: {device_name} ({device_ip}) - {e}")
        
        print(f"  ✅ Importados: {imported_count}")
        if duplicates_in_file > 0:
            print(f"  ⚠️  Duplicatas encontradas: {duplicates_in_file}")
        if invalid_data > 0:
            print(f"  ❌ Dados inválidos: {invalid_data}")
        
        total_imported += imported_count
        conn.commit()
    
    conn.close()
    
    print(f"\n{'='*60}")
    print(f"✅ IMPORTAÇÃO CONCLUÍDA COM NORMALIZAÇÃO")
    print(f"{'='*60}")
    print(f"Total de dispositivos importados: {total_imported}")
    print(f"Total de duplicatas evitadas: {duplicates}")
    print(f"Dados inválidos/pulados: {invalid_data}")
    print(f"Database: {db_path}")
    print(f"{'='*60}\n")

if __name__ == '__main__':
    csv_path = Path(__file__).parent.parent / 'CSV'
    db_path = Path(__file__).parent.parent / 'database' / 'network_monitor.db'
    
    print(f"CSV Path: {csv_path}")
    print(f"Database Path: {db_path}")
    
    if not csv_path.exists():
        print(f"❌ Diretório CSV não encontrado: {csv_path}")
        sys.exit(1)
    
    import_csv_to_db(csv_path, db_path)
