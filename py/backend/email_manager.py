#!/usr/bin/env python3
"""
Gerenciador de emails para relatórios de rede
"""

import smtplib
from email.mime.text import MIMEText
from email.mime.multipart import MIMEMultipart
from datetime import datetime
import logging

logger = logging.getLogger(__name__)

# Configurações de email
SMTP_SERVER = ''
SMTP_PORT = 587
SMTP_PORT_SSL = 465
SENDER_EMAIL = ''
SENDER_USER = ''
SENDER_PASSWORD = ''
USE_TLS = True
USE_SSL = False  # Vamos usar TLS (587), não SSL (465)

class EmailManager:
    """Gerenciador de envio de emails"""
    
    @staticmethod
    def send_daily_report(recipient_email, devices_data, offline_devices):
        """
        Envia relatório diário de status da rede
        
        Args:
            recipient_email: Email do destinatário
            devices_data: Dict com total, online, offline, error
            offline_devices: Lista de dispositivos offline
        """
        try:
            # Construir o relatório
            total = devices_data.get('total_devices', 0)
            online = devices_data.get('online', 0)
            offline = devices_data.get('offline', 0)
            percentage = devices_data.get('percentage_online', 0)
            
            # Conteúdo HTML do email
            if offline_devices and len(offline_devices) > 0:
                status = "⚠️ ATENÇÃO"
                subject = "⚠️ Relatório de Rede - Dispositivos Offline Detectados"
                devices_html = "".join([
                    f'<tr><td>{d.get("device_name", "N/A")}</td>'
                    f'<td>{d.get("device_ip", "N/A")}</td>'
                    f'<td>{d.get("category", "N/A")}</td>'
                    f'<td style="color: #dc2626;">{d.get("current_status", "unknown")}</td></tr>'
                    for d in offline_devices
                ])
            else:
                status = "✅ OK"
                subject = "✅ Relatório de Rede - Todos os Dispositivos Online"
                devices_html = '<tr><td colspan="4" style="text-align: center; color: #16a34a; font-weight: bold;">Todos os dispositivos estão operacionais</td></tr>'
            
            html_content = f"""
            <html>
                <head>
                    <style>
                        body {{ font-family: Arial, sans-serif; color: #333; }}
                        .container {{ max-width: 800px; margin: 0 auto; padding: 20px; }}
                        .header {{ background-color: #007AFF; color: white; padding: 15px; border-radius: 5px; text-align: center; }}
                        .status-badge {{ 
                            display: inline-block; 
                            padding: 10px 15px; 
                            border-radius: 5px; 
                            font-weight: bold; 
                            font-size: 18px;
                            margin: 10px 0;
                        }}
                        .status-ok {{ background-color: #d1fae5; color: #065f46; }}
                        .status-warning {{ background-color: #fed7aa; color: #92400e; }}
                        .stats {{ 
                            display: grid; 
                            grid-template-columns: 1fr 1fr 1fr 1fr; 
                            gap: 10px; 
                            margin: 20px 0;
                        }}
                        .stat-box {{ 
                            background-color: #f5f5f5; 
                            padding: 15px; 
                            border-radius: 5px; 
                            text-align: center;
                        }}
                        .stat-number {{ font-size: 24px; font-weight: bold; color: #007AFF; }}
                        .stat-label {{ font-size: 12px; color: #666; margin-top: 5px; }}
                        table {{ width: 100%; border-collapse: collapse; margin: 20px 0; }}
                        th {{ background-color: #f5f5f5; padding: 10px; text-align: left; border-bottom: 2px solid #ddd; }}
                        td {{ padding: 10px; border-bottom: 1px solid #ddd; }}
                        tr:hover {{ background-color: #f9f9f9; }}
                        .footer {{ text-align: center; color: #999; font-size: 12px; margin-top: 30px; padding-top: 20px; border-top: 1px solid #ddd; }}
                    </style>
                </head>
                <body>
                    <div class="container">
                        <div class="header">
                            <h1>📊 Relatório de Monitoramento de Rede</h1>
                            <p>{datetime.now().strftime('%d de %B de %Y às %H:%M')}</p>
                        </div>
                        
                        <div class="status-badge {'status-ok' if not offline_devices or len(offline_devices) == 0 else 'status-warning'}">
                            {status}
                        </div>
                        
                        <div class="stats">
                            <div class="stat-box">
                                <div class="stat-number">{total}</div>
                                <div class="stat-label">Total de Dispositivos</div>
                            </div>
                            <div class="stat-box">
                                <div class="stat-number" style="color: #16a34a;">{online}</div>
                                <div class="stat-label">Online</div>
                            </div>
                            <div class="stat-box">
                                <div class="stat-number" style="color: #dc2626;">{offline}</div>
                                <div class="stat-label">Offline</div>
                            </div>
                            <div class="stat-box">
                                <div class="stat-number">{percentage:.2f}%</div>
                                <div class="stat-label">Disponibilidade</div>
                            </div>
                        </div>
                        
                        <h2>Detalhes dos Dispositivos</h2>
                        <table>
                            <thead>
                                <tr>
                                    <th>Nome do Dispositivo</th>
                                    <th>IP</th>
                                    <th>Categoria</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {devices_html}
                            </tbody>
                        </table>
                        
                        <div class="footer">
                            <p>Este é um relatório automático do Sistema de Monitoramento de Rede</p>
                            <p>Este é um endereço demonstrativo. Não inclua dados reais neste relatório.</p>
                        </div>
                    </div>
                </body>
            </html>
            """
            
            # Criar e enviar email
            message = MIMEMultipart('alternative')
            message['Subject'] = subject
            message['From'] = SENDER_EMAIL
            message['To'] = recipient_email
            
            part = MIMEText(html_content, 'html')
            message.attach(part)
            
            # Conectar ao servidor SMTP e enviar
            if USE_TLS:
                server = smtplib.SMTP(SMTP_SERVER, SMTP_PORT)
                server.starttls()
            else:
                server = smtplib.SMTP_SSL(SMTP_SERVER, SMTP_PORT_SSL)
            
            server.login(SENDER_USER, SENDER_PASSWORD)
            server.sendmail(SENDER_EMAIL, recipient_email, message.as_string())
            server.quit()
            
            logger.info(f"✅ Email enviado com sucesso para {recipient_email}")
            return True, "Email enviado com sucesso"
            
        except smtplib.SMTPAuthenticationError as e:
            logger.error(f"❌ Erro de autenticação SMTP: {e}")
            return False, f"Erro de autenticação: {str(e)}"
        except smtplib.SMTPException as e:
            logger.error(f"❌ Erro SMTP: {e}")
            return False, f"Erro SMTP: {str(e)}"
        except Exception as e:
            logger.error(f"❌ Erro ao enviar email: {e}")
            return False, f"Erro: {str(e)}"

    @staticmethod
    def test_connection():
        """Testa a conexão com o servidor SMTP"""
        try:
            if USE_TLS:
                server = smtplib.SMTP(SMTP_SERVER, SMTP_PORT)
                server.starttls()
            else:
                server = smtplib.SMTP_SSL(SMTP_SERVER, SMTP_PORT_SSL)
            
            server.login(SENDER_USER, SENDER_PASSWORD)
            server.quit()
            
            logger.info("✅ Conexão SMTP testada com sucesso")
            return True, "Conexão estabelecida"
        except Exception as e:
            logger.error(f"❌ Erro ao testar conexão SMTP: {e}")
            return False, str(e)
