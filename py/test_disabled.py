#!/usr/bin/env python3
import urllib.request
import json

try:
    response = urllib.request.urlopen('http://127.0.0.1:5000/api/devices/disabled')
    data = json.loads(response.read().decode())
    print(f'Total disabled devices: {data["total"]}')
    
    for device in data['devices']:
        if device['device_ip'] == '127.0.0.1':
            print(f'Device found: {device["device_name"]} - {device["device_ip"]}')
            break
    else:
        if data['total'] > 0:
            print(f'Disabled devices exist but the demo device was not found')
            print(f'First disabled device: {data["devices"][0]["device_name"]} ({data["devices"][0]["device_ip"]})')
        else:
            print('No disabled devices found')
        
except Exception as e:
    print(f'Error: {e}')
