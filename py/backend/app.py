#!/usr/bin/env python3
"""
Backend do Monitor de Rede
API REST com pings automáticos usando APScheduler
"""

import sqlite3
import ping3
import json
from datetime import datetime, timedelta
from pathlib import Path
from flask import Flask, jsonify, request, send_from_directory
from flask_cors import CORS
from apscheduler.schedulers.background import BackgroundScheduler
from apscheduler.executors.pool import ThreadPoolExecutor
from threading import Lock
import logging
import os

# Importar gerenciador de emails
from py.backend.email_manager import EmailManager

# Configuração de logging
logging.basicConfig(level=logging.INFO)
logger = logging.getLogger(__name__)

app = Flask(__name__)
CORS(app, origins=os.getenv('CORS_ORIGINS', 'http://127.0.0.1:5000').split(','))

# Configurações
DB_PATH = Path(__file__).parent.parent / 'database' / 'network_monitor.db'
FRONTEND_PATH = Path(__file__).parent.parent / 'frontend'
CONFIG_PATH = Path(__file__).parent / 'email_config.json'
PING_INTERVAL = 30  # segundos
PING_TIMEOUT = 4  # segundos
db_lock = Lock()

# Scheduler global
scheduler = None

class ConfigManager:
    """Gerenciador de configurações de email"""
    
    @staticmethod
    def get_default_config():
        """Retorna configuração padrão"""
        return {
            'smtp_server': '',
            'smtp_port': 587,
            'smtp_protocol': 'TLS',
            'smtp_username': '',
            'smtp_password': '',
            'email_from': '',
            'email_from_name': 'Network Monitor',
            'email_to': '',
            'schedule_hour': 8,
            'schedule_minute': 0,
            'enabled': False,
            'created_at': datetime.now().isoformat(),
            'updated_at': datetime.now().isoformat()
        }
    
    @staticmethod
    def load_config():
        """Carrega configuração do arquivo JSON"""
        try:
            if CONFIG_PATH.exists():
                with open(CONFIG_PATH, 'r', encoding='utf-8') as f:
                    config = json.load(f)
                    return config
            else:
                return ConfigManager.get_default_config()
        except Exception as e:
            logger.error(f"Erro ao carregar configuração: {e}")
            return ConfigManager.get_default_config()
    
    @staticmethod
    def save_config(config):
        """Salva configuração no arquivo JSON"""
        try:
            config['updated_at'] = datetime.now().isoformat()
            with open(CONFIG_PATH, 'w', encoding='utf-8') as f:
                json.dump(config, f, indent=2, ensure_ascii=False)
            logger.info(f"✅ Configuração de email salva com sucesso")
            return True, "Configuração salva com sucesso"
        except Exception as e:
            logger.error(f"Erro ao salvar configuração: {e}")
            return False, f"Erro ao salvar: {str(e)}"
    
    @staticmethod
    def validate_config(config):
        """Valida configuração"""
        errors = []
        
        if not config.get('smtp_server'):
            errors.append("Servidor SMTP é obrigatório")
        if not config.get('smtp_port'):
            errors.append("Porta SMTP é obrigatória")
        if not config.get('email_from'):
            errors.append("Email remetente é obrigatório")
        if not config.get('email_to'):
            errors.append("Email destinatário é obrigatório")
        if not isinstance(config.get('schedule_hour'), (int, str)):
            errors.append("Hora de agendamento inválida")
        
        if errors:
            return False, errors
        return True, []

class DatabaseManager:
    """Gerenciador de banco de dados"""
    
    @staticmethod
    def get_db():
        """Conecta ao banco de dados"""
        conn = sqlite3.connect(str(DB_PATH))
        conn.row_factory = sqlite3.Row
        return conn
    
    @staticmethod
    def get_all_devices():
        """Retorna todos os dispositivos habilitados"""
        with db_lock:
            conn = DatabaseManager.get_db()
            cursor = conn.cursor()
            
            cursor.execute('''
                SELECT d.*, 
                       (SELECT status FROM status_history 
                        WHERE device_ip = d.device_ip 
                        ORDER BY checked_at DESC LIMIT 1) as current_status,
                       (SELECT response_time FROM status_history 
                        WHERE device_ip = d.device_ip 
                        ORDER BY checked_at DESC LIMIT 1) as last_response_time
                FROM devices d
                WHERE d.enabled = 1
                ORDER BY d.category, d.device_name
            ''')
            
            devices = [dict(row) for row in cursor.fetchall()]
            conn.close()
        
        return devices
    
    @staticmethod
    def get_devices_by_category(category):
        """Retorna dispositivos habilitados de uma categoria"""
        with db_lock:
            conn = DatabaseManager.get_db()
            cursor = conn.cursor()
            
            cursor.execute('''
                SELECT d.*, 
                       (SELECT status FROM status_history 
                        WHERE device_ip = d.device_ip 
                        ORDER BY checked_at DESC LIMIT 1) as current_status,
                       (SELECT response_time FROM status_history 
                        WHERE device_ip = d.device_ip 
                        ORDER BY checked_at DESC LIMIT 1) as last_response_time
                FROM devices d
                WHERE d.category = ? AND d.enabled = 1
                ORDER BY d.device_name
            ''', (category,))
            
            devices = [dict(row) for row in cursor.fetchall()]
            conn.close()
        
        return devices
    
    @staticmethod
    def get_device_by_ip(ip):
        """Retorna dispositivo por IP"""
        with db_lock:
            conn = DatabaseManager.get_db()
            cursor = conn.cursor()
            
            cursor.execute('''
                SELECT d.*, 
                       (SELECT status FROM status_history 
                        WHERE device_ip = d.device_ip 
                        ORDER BY checked_at DESC LIMIT 1) as current_status,
                       (SELECT response_time FROM status_history 
                        WHERE device_ip = d.device_ip 
                        ORDER BY checked_at DESC LIMIT 1) as last_response_time
                FROM devices d
                WHERE d.device_ip = ?
            ''', (ip,))
            
            row = cursor.fetchone()
            device = dict(row) if row else None
            conn.close()
        
        return device
    
    @staticmethod
    def get_device_history(ip, hours=24):
        """Retorna histórico de um dispositivo"""
        with db_lock:
            conn = DatabaseManager.get_db()
            cursor = conn.cursor()
            
            time_limit = datetime.now() - timedelta(hours=hours)
            
            cursor.execute('''
                SELECT * FROM status_history
                WHERE device_ip = ? AND checked_at >= ?
                ORDER BY checked_at DESC
                LIMIT 1000
            ''', (ip, time_limit.isoformat()))
            
            history = [dict(row) for row in cursor.fetchall()]
            conn.close()
        
        return history
    
    @staticmethod
    def get_categories():
        """Retorna todas as categorias"""
        with db_lock:
            conn = DatabaseManager.get_db()
            cursor = conn.cursor()
            
            cursor.execute('SELECT DISTINCT category FROM devices ORDER BY category')
            categories = [row[0] for row in cursor.fetchall()]
            conn.close()
        
        return categories
    
    @staticmethod
    def update_device_status(ip, status, response_time=None):
        """Atualiza status de um dispositivo"""
        with db_lock:
            conn = DatabaseManager.get_db()
            cursor = conn.cursor()
            
            try:
                cursor.execute('''
                    INSERT INTO status_history (device_ip, status, response_time)
                    VALUES (?, ?, ?)
                ''', (ip, status, response_time))
                
                cursor.execute('''
                    UPDATE devices SET updated_at = CURRENT_TIMESTAMP
                    WHERE device_ip = ?
                ''', (ip,))
                
                conn.commit()
            finally:
                conn.close()

class PingManager:
    """Gerenciador de pings"""
    
    @staticmethod
    def ping_device(ip, timeout=PING_TIMEOUT):
        """Faz ping em um dispositivo"""
        try:
            response_time = ping3.ping(ip, timeout=timeout)
            
            if response_time is not None:
                return {
                    'status': 'online',
                    'response_time': round(response_time * 1000, 2),  # converter para ms
                    'timestamp': datetime.now().isoformat()
                }
            else:
                return {
                    'status': 'offline',
                    'response_time': None,
                    'timestamp': datetime.now().isoformat()
                }
        except Exception as e:
            logger.warning(f"Dispositivo offline ou inacessível {ip}: {e}")
            return {
                'status': 'offline',
                'response_time': None,
                'timestamp': datetime.now().isoformat()
            }
    
    @staticmethod
    def ping_all_devices():
        """Faz ping em todos os dispositivos de forma paralela"""
        from concurrent.futures import ThreadPoolExecutor, as_completed
        
        logger.info("🔄 Iniciando varredura de pings...")
        # Apenas dispositivos habilitados
        all_devices = DatabaseManager.get_all_devices()
        # Garantir que retornou lista de dicts (evita erro: 'str' object has no attribute 'get')
        if not isinstance(all_devices, list):
            logger.error(f"all_devices inesperado (não é lista): {type(all_devices)}")
            all_devices = []

        devices = []
        for d in all_devices:
            if isinstance(d, dict):
                if d.get('enabled', 1) == 1:
                    devices.append(d)
            else:
                logger.warning(f"Item em all_devices não é dict: {type(d)} => {d}")

        
        results = {
            'online': 0,
            'offline': 0,
            'error': 0,
            'timestamp': datetime.now().isoformat()
        }
        
        # Usar ThreadPool para fazer pings em paralelo
        with ThreadPoolExecutor(max_workers=10) as executor:
            future_to_ip = {
                executor.submit(PingManager.ping_device, device['device_ip']): device['device_ip'] 
                for device in devices
            }
            
            for future in as_completed(future_to_ip):
                ip = future_to_ip[future]
                try:
                    result = future.result()
                    status = result['status']
                    response_time = result.get('response_time')
                    
                    DatabaseManager.update_device_status(ip, status, response_time)
                    
                    if status == 'online':
                        results['online'] += 1
                    elif status == 'offline':
                        results['offline'] += 1
                    else:
                        results['error'] += 1
                except Exception as e:
                    logger.error(f"Erro ao processar resultado de ping para {ip}: {e}")
                    results['error'] += 1
        
        logger.info(f"✅ Varredura concluída - Online: {results['online']}, Offline: {results['offline']}, Erros: {results['error']}")
        return results

def ensure_database_schema():
    """Garante que o banco de dados tem todas as colunas necessárias"""
    try:
        with db_lock:
            conn = DatabaseManager.get_db()
            cursor = conn.cursor()
            
            # Verificar se coluna 'enabled' existe
            cursor.execute("PRAGMA table_info(devices)")
            columns = [row[1] for row in cursor.fetchall()]
            
            if 'enabled' not in columns:
                logger.info("Adicionando coluna 'enabled' ao banco de dados...")
                cursor.execute('ALTER TABLE devices ADD COLUMN enabled INTEGER DEFAULT 1')
                conn.commit()
                logger.info("✅ Coluna 'enabled' adicionada com sucesso")
            
            conn.close()
    except Exception as e:
        logger.error(f"Erro ao validar schema: {e}")

def send_daily_report():
    """Envia relatório diário de status da rede"""
    try:
        recipient_email = os.getenv('NM_EMAIL_TO', 'operator@example.test')
        
        # Obter dados dos dispositivos
        devices = DatabaseManager.get_all_devices()
        
        online = sum(1 for d in devices if d.get('current_status') == 'online')
        offline = sum(1 for d in devices if d.get('current_status') in ['offline', 'error', 'unknown', None])
        
        devices_data = {
            'total_devices': len(devices),
            'online': online,
            'offline': offline,
            'error': 0,
            'unknown': 0,
            'percentage_online': round((online / len(devices) * 100), 2) if devices else 0
        }
        
        # Obter dispositivos offline
        offline_devices = [d for d in devices if d.get('current_status') in ['offline', 'error', 'unknown', None]]
        
        # Enviar email
        success, message = EmailManager.send_daily_report(recipient_email, devices_data, offline_devices)
        
        if success:
            logger.info(f"✅ Relatório diário enviado com sucesso para {recipient_email}")
        else:
            logger.error(f"❌ Erro ao enviar relatório: {message}")
            
    except Exception as e:
        logger.error(f"❌ Erro ao enviar relatório diário: {e}")

def init_scheduler():
    """Inicializa o scheduler de pings"""
    global scheduler
    
    # Garantir schema do banco
    ensure_database_schema()
    
    scheduler = BackgroundScheduler(
        executors={
            'default': ThreadPoolExecutor(max_workers=5)
        }
    )
    scheduler.add_job(
        PingManager.ping_all_devices,
        'interval',
        seconds=PING_INTERVAL,
        id='ping_all_devices',
        name='Ping de todos os dispositivos',
        replace_existing=True
    )
    
    # Job para enviar relatório diário às 8:00 da manhã
    scheduler.add_job(
        send_daily_report,
        'cron',
        hour=8,
        minute=0,
        id='daily_report',
        name='Relatório diário de status',
        replace_existing=True
    )
    
    scheduler.start()
    logger.info(f"✅ Scheduler iniciado - Intervalo de ping: {PING_INTERVAL}s")
    logger.info("✅ Relatório diário agendado para 08:00")

# ============================================
# API REST Endpoints
# ============================================

@app.route('/api/health', methods=['GET'])
def health():
    """Verifica saúde da API"""
    try:
        conn = DatabaseManager.get_db()
        cursor = conn.cursor()
        cursor.execute('SELECT COUNT(*) FROM devices')
        device_count = cursor.fetchone()[0]
        conn.close()
        
        return jsonify({
            'status': 'healthy',
            'devices_count': device_count,
            'scheduler_running': scheduler.running if scheduler else False,
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        return jsonify({'status': 'error', 'message': str(e)}), 500

@app.route('/api/devices', methods=['GET'])
def get_devices():
    """Retorna todos os dispositivos"""
    try:
        devices = DatabaseManager.get_all_devices()
        return jsonify({
            'total': len(devices),
            'devices': devices,
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        logger.error(f"Erro ao buscar dispositivos: {e}")
        return jsonify({'error': str(e)}), 500

@app.route('/api/categories', methods=['GET'])
def get_categories():
    """Retorna categorias de dispositivos"""
    try:
        categories = DatabaseManager.get_categories()
        
        # Contar dispositivos por categoria
        stats = {}
        for category in categories:
            devices = DatabaseManager.get_devices_by_category(category)
            online = sum(1 for d in devices if d.get('current_status') == 'online')
            # Contar offline + error + unknown como indisponível
            offline = sum(1 for d in devices if d.get('current_status') in ['offline', 'error', 'unknown', None])
            
            stats[category] = {
                'total': len(devices),
                'online': online,
                'offline': offline,
                'error': 0,  # Mantido para compatibilidade com frontend
                'percentage_online': round((online / len(devices) * 100), 2) if devices else 0
            }
        
        return jsonify({
            'categories': stats,
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        logger.error(f"Erro ao buscar categorias: {e}")
        return jsonify({'error': str(e)}), 500

@app.route('/api/category/<category>', methods=['GET'])
def get_devices_by_category_endpoint(category):
    """Retorna dispositivos de uma categoria"""
    try:
        devices = DatabaseManager.get_devices_by_category(category)
        
        online = sum(1 for d in devices if d.get('current_status') == 'online')
        # Contar offline + error + unknown como indisponível
        offline = sum(1 for d in devices if d.get('current_status') in ['offline', 'error', 'unknown', None])
        
        return jsonify({
            'category': category,
            'total': len(devices),
            'online': online,
            'offline': offline,
            'error': 0,  # Mantido para compatibilidade com frontend
            'devices': devices,
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        logger.error(f"Erro ao buscar categoria {category}: {e}")
        return jsonify({'error': str(e)}), 500

@app.route('/api/device/<ip>', methods=['GET'])
def get_device_endpoint(ip):
    """Retorna detalhes de um dispositivo"""
    try:
        device = DatabaseManager.get_device_by_ip(ip)
        
        if not device:
            return jsonify({'error': 'Dispositivo não encontrado'}), 404
        
        return jsonify({
            'device': device,
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        logger.error(f"Erro ao buscar dispositivo {ip}: {e}")
        return jsonify({'error': str(e)}), 500

@app.route('/api/device/<ip>/history', methods=['GET'])
def get_device_history_endpoint(ip):
    """Retorna histórico de um dispositivo"""
    try:
        hours = request.args.get('hours', 24, type=int)
        history = DatabaseManager.get_device_history(ip, hours)
        device = DatabaseManager.get_device_by_ip(ip)
        
        if not device:
            return jsonify({'error': 'Dispositivo não encontrado'}), 404
        
        return jsonify({
            'device_name': device['device_name'],
            'device_ip': ip,
            'history': history,
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        logger.error(f"Erro ao buscar histórico de {ip}: {e}")
        return jsonify({'error': str(e)}), 500

@app.route('/api/device/<ip>/ping', methods=['POST'])
def ping_device_endpoint(ip):
    """Força um ping em um dispositivo"""
    try:
        result = PingManager.ping_device(ip)
        DatabaseManager.update_device_status(ip, result['status'], result.get('response_time'))
        
        return jsonify({
            'device_ip': ip,
            'result': result,
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        logger.error(f"Erro ao fazer ping em {ip}: {e}")
        return jsonify({'error': str(e)}), 500

@app.route('/api/stats', methods=['GET'])
def get_stats():
    """Retorna estatísticas gerais"""
    try:
        devices = DatabaseManager.get_all_devices()
        
        online = sum(1 for d in devices if d.get('current_status') == 'online')
        # Contar offline + error + unknown como indisponível
        offline = sum(1 for d in devices if d.get('current_status') in ['offline', 'error', 'unknown', None])
        
        avg_response_time = 0
        response_times = [d.get('last_response_time') for d in devices if d.get('last_response_time')]
        if response_times:
            avg_response_time = round(sum(response_times) / len(response_times), 2)
        
        return jsonify({
            'total_devices': len(devices),
            'online': online,
            'offline': offline,
            'error': 0,  # Incluído em offline
            'unknown': 0,  # Incluído em offline
            'percentage_online': round((online / len(devices) * 100), 2) if devices else 0,
            'average_response_time_ms': avg_response_time,
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        logger.error(f"Erro ao buscar estatísticas: {e}")
        return jsonify({'error': str(e)}), 500

@app.route('/api/scheduler/start', methods=['POST'])
def start_scheduler_endpoint():
    """Inicia o scheduler"""
    try:
        if scheduler and not scheduler.running:
            scheduler.start()
            return jsonify({'message': 'Scheduler iniciado'}), 200
        elif scheduler and scheduler.running:
            return jsonify({'message': 'Scheduler já está rodando'}), 200
        else:
            return jsonify({'error': 'Scheduler não foi inicializado'}), 500
    except Exception as e:
        return jsonify({'error': str(e)}), 500

@app.route('/api/scheduler/stop', methods=['POST'])
def stop_scheduler_endpoint():
    """Para o scheduler"""
    try:
        if scheduler and scheduler.running:
            scheduler.pause()
            return jsonify({'message': 'Scheduler pausado'}), 200
        else:
            return jsonify({'message': 'Scheduler já está parado'}), 200
    except Exception as e:
        return jsonify({'error': str(e)}), 500

@app.route('/api/scheduler/status', methods=['GET'])
def scheduler_status():
    """Retorna status do scheduler"""
    try:
        jobs = []
        if scheduler:
            for job in scheduler.get_jobs():
                jobs.append({
                    'id': job.id,
                    'name': job.name,
                    'next_run_time': str(job.next_run_time)
                })
        
        return jsonify({
            'running': scheduler.running if scheduler else False,
            'jobs': jobs,
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        return jsonify({'error': str(e)}), 500

@app.route('/api/email/test', methods=['POST'])
def test_email_connection():
    """Testa conexão SMTP"""
    try:
        success, message = EmailManager.test_connection()
        return jsonify({
            'success': success,
            'message': message,
            'timestamp': datetime.now().isoformat()
        }), 200 if success else 500
    except Exception as e:
        return jsonify({'error': str(e)}), 500

@app.route('/api/email/send-report', methods=['POST'])
def send_report_now():
    """Envia relatório manualmente"""
    try:
        send_daily_report()
        return jsonify({
            'message': 'Relatório enviado com sucesso',
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        logger.error(f"Erro ao enviar relatório: {e}")
        return jsonify({'error': str(e)}), 500

@app.route('/api/email/config', methods=['GET'])
def get_email_config():
    """Obtém configuração de email atual"""
    try:
        logger.info(f"Carregando configuração de: {CONFIG_PATH}")
        config = ConfigManager.load_config()
        logger.info(f"Configuração carregada: {config}")
        return jsonify({
            'success': True,
            'config': config,
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        import traceback
        logger.error(f"Erro ao obter configuração: {e}")
        logger.error(traceback.format_exc())
        return jsonify({'error': str(e)}), 500

@app.route('/api/email/config', methods=['PUT', 'POST'])
def update_email_config():
    """Atualiza configuração de email"""
    try:
        data = request.get_json()
        
        # Validar configuração
        is_valid, errors = ConfigManager.validate_config(data)
        if not is_valid:
            return jsonify({
                'success': False,
                'errors': errors,
                'timestamp': datetime.now().isoformat()
            }), 400
        
        # Salvar configuração
        success, message = ConfigManager.save_config(data)
        
        if success:
            # Atualizar EmailManager com novas credenciais
            EmailManager.SMTP_SERVER = data.get('smtp_server', 'smtplw.com.br')
            EmailManager.SMTP_PORT = data.get('smtp_port', 587)
            EmailManager.SMTP_USERNAME = data.get('smtp_username', '')
            EmailManager.SMTP_PASSWORD = data.get('smtp_password', '')
            EmailManager.SENDER_EMAIL = data.get('email_from', '')
            EmailManager.SENDER_NAME = data.get('email_from_name', 'Network Monitor')
            
            # Se hora de agendamento mudou, atualizar scheduler
            if scheduler and scheduler.running:
                hour = int(data.get('schedule_hour', 8))
                minute = int(data.get('schedule_minute', 0))
                
                scheduler.reschedule_job(
                    'daily_report',
                    trigger='cron',
                    hour=hour,
                    minute=minute
                )
                logger.info(f"✅ Scheduler atualizado para {hour:02d}:{minute:02d}")
            
            return jsonify({
                'success': True,
                'message': message,
                'config': data,
                'timestamp': datetime.now().isoformat()
            }), 200
        else:
            return jsonify({
                'success': False,
                'error': message,
                'timestamp': datetime.now().isoformat()
            }), 500
    except Exception as e:
        logger.error(f"Erro ao atualizar configuração: {e}")
        return jsonify({'error': str(e)}), 500

@app.route('/api/email/config/reset', methods=['POST'])
def reset_email_config():
    """Reseta configuração de email para padrão"""
    try:
        default_config = ConfigManager.get_default_config()
        success, message = ConfigManager.save_config(default_config)
        
        if success:
            return jsonify({
                'success': True,
                'message': 'Configuração resetada para padrão',
                'config': default_config,
                'timestamp': datetime.now().isoformat()
            }), 200
        else:
            return jsonify({
                'success': False,
                'error': message,
                'timestamp': datetime.now().isoformat()
            }), 500
    except Exception as e:
        logger.error(f"Erro ao resetar configuração: {e}")
        return jsonify({'error': str(e)}), 500

@app.route('/api/devices/batch-toggle', methods=['POST'])
def batch_toggle_devices():
    """Alterna múltiplos dispositivos de uma vez"""
    try:
        data = request.get_json()
        device_ips = data.get('device_ips', [])
        enabled = data.get('enabled', 0)  # 0 = desabilitar, 1 = habilitar
        
        if not device_ips:
            return jsonify({'error': 'Nenhum dispositivo selecionado'}), 400
        
        with db_lock:
            conn = DatabaseManager.get_db()
            cursor = conn.cursor()
            
            updated = 0
            for ip in device_ips:
                cursor.execute('UPDATE devices SET enabled = ? WHERE device_ip = ?', (enabled, ip))
                updated += cursor.rowcount
            
            conn.commit()
            conn.close()
        
        action = 'habilitados' if enabled else 'desabilitados'
        logger.info(f"{updated} dispositivos {action}")
        
        return jsonify({
            'updated': updated,
            'enabled': enabled,
            'message': f'{updated} dispositivo(s) {action}',
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        logger.error(f"Erro ao alterar múltiplos dispositivos: {e}")
        return jsonify({'error': str(e)}), 500

@app.route('/api/device/<ip>/toggle-enabled', methods=['POST', 'GET'])
def toggle_device_enabled(ip):
    """Habilita ou desabilita um dispositivo na varredura"""
    try:
        with db_lock:
            conn = DatabaseManager.get_db()
            cursor = conn.cursor()
            
            # Obter status atual
            cursor.execute('SELECT enabled FROM devices WHERE device_ip = ?', (ip,))
            result = cursor.fetchone()
            
            if not result:
                conn.close()
                return jsonify({'error': 'Dispositivo não encontrado'}), 404
            
            current_enabled = result[0]
            new_enabled = 0 if current_enabled else 1
            
            # Atualizar
            cursor.execute('UPDATE devices SET enabled = ? WHERE device_ip = ?', (new_enabled, ip))
            conn.commit()
            conn.close()
        
        action = 'habilitado' if new_enabled else 'desabilitado'
        logger.info(f"Device {ip} {action}")
        
        return jsonify({
            'device_ip': ip,
            'enabled': new_enabled,
            'message': f'Dispositivo {action}',
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        logger.error(f"Erro ao alternar dispositivo {ip}: {e}")
        return jsonify({'error': str(e)}), 500

@app.route('/api/devices/disabled', methods=['GET'])
def get_disabled_devices():
    """Retorna dispositivos desabilitados"""
    try:
        with db_lock:
            conn = DatabaseManager.get_db()
            cursor = conn.cursor()
            
            cursor.execute('''
                SELECT d.*, 
                       (SELECT status FROM status_history 
                        WHERE device_ip = d.device_ip 
                        ORDER BY checked_at DESC LIMIT 1) as current_status,
                       (SELECT response_time FROM status_history 
                        WHERE device_ip = d.device_ip 
                        ORDER BY checked_at DESC LIMIT 1) as last_response_time
                FROM devices d
                WHERE d.enabled = 0
                ORDER BY d.category, d.device_name
            ''')
            
            devices = [dict(row) for row in cursor.fetchall()]
            conn.close()
        
        return jsonify({
            'total': len(devices),
            'devices': devices,
            'timestamp': datetime.now().isoformat()
        }), 200
    except Exception as e:
        logger.error(f"Erro ao buscar dispositivos desabilitados: {e}")
        return jsonify({'error': str(e)}), 500

# Rotas de arquivos estáticos - Deve ser por ÚLTIMO
@app.route('/', methods=['GET'])
def serve_dashboard():
    """Serve o dashboard HTML"""
    return send_from_directory(str(FRONTEND_PATH), 'index.html')

@app.route('/<path:filename>', methods=['GET'])
def serve_static(filename):
    """Serve arquivos estáticos"""
    return send_from_directory(str(FRONTEND_PATH), filename)

@app.errorhandler(404)
def not_found(error):
    return jsonify({'error': 'Endpoint não encontrado'}), 404

@app.errorhandler(500)
def internal_error(error):
    return jsonify({'error': 'Erro interno do servidor'}), 500

if __name__ == '__main__':
    logger.info("🚀 Iniciando Network Monitor Backend...")
    
    # Verificar se o banco de dados existe
    if not DB_PATH.exists():
        logger.error(f"❌ Banco de dados não encontrado: {DB_PATH}")
        logger.info("Execute primeiro: python backend/import_csv_to_db.py")
        exit(1)
    
    logger.info(f"✅ Banco de dados encontrado: {DB_PATH}")
    
    # Inicializar scheduler
    init_scheduler()
    
    # Iniciar servidor Flask
    logger.info("Servidor demonstrativo iniciado em http://127.0.0.1:5000")
    app.run(host='0.0.0.0', port=5000, debug=False, threaded=True)
