"""Revoke only the prepared E2E member; never operate on the application database."""

import os
from pathlib import Path
import sqlite3

repo = Path(__file__).resolve().parents[2]
test_root = (repo / '.local-work').resolve()
database = Path(os.environ['E2E_REVOKED_MEMBER_DB']).resolve(strict=True)
if not database.is_relative_to(test_root) or not database.is_file():
    raise RuntimeError('The fixture database must be a file under this repository\'s .local-work directory.')

db = sqlite3.connect(database, isolation_level=None)
rows = db.execute("""select m.id from finance_scope_members m join users u on u.id=m.user_id
join projects p on p.finance_scope_id=m.finance_scope_id
where u.email='e2e-membership-revoked-20261206@example.test' and p.code='E2E-1783143216030' and m.status='active'
and exists(select 1 from model_has_roles r where r.model_id=u.id and r.finance_scope_id=m.finance_scope_id)""").fetchall()
if len(rows) != 1:
    raise RuntimeError('Expected exactly one active membership and retained role for the prepared E2E user.')
changed = db.execute("update finance_scope_members set status='removed',removed_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP where id=? and status='active'", rows[0]).rowcount
if changed != 1:
    raise RuntimeError('The E2E membership changed before it could be revoked.')
print('Fixture membership removed; role retained')
