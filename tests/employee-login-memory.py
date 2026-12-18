"""Exercise the employee page with the container's 256 MB limit, without the suite's 512 MB override."""
from pathlib import Path
import os
import shutil
import subprocess
import sys
import xml.etree.ElementTree as ET

repo = Path(__file__).resolve().parents[1]
env = dict(os.environ)
for entry in ET.parse(repo / 'phpunit.xml').findall('./php/env'):
    env[entry.attrib['name']] = entry.attrib['value']
php = env.get('PHP_BINARY', shutil.which('php') or 'php')
result = subprocess.run([php, '-d', 'memory_limit=256M', 'vendor/bin/phpunit', '--no-configuration',
                         '--bootstrap', 'vendor/autoload.php', '--no-progress', '--filter',
                         'test_employee_login_page_renders_successfully', 'tests/Feature/Auth/LoginTest.php'],
                        cwd=repo, env=env)
sys.exit(result.returncode)
