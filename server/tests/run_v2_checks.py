"""Run the server regression suites and report each failure (requires the documented local fixture)."""
import os, subprocess, sys
from pathlib import Path
root=Path(__file__).resolve().parent
names=["oauth", "upload", "features", "registry_ai", "phase5", "signers", "portal", "clients", "collaboration", "task_context", "preview_semantic", "data_quality", "upgrade16", "v17_core", "v17_schedule", "v17_integration", "memory_graph", "workflow_v2", "documents_v2", "proposal_hub", "ai_engine_v2", "ai_native_adapters", "v2_backup", "v21_agents", "v21_bot", "v21_identity", "v21_proposals", "v21_reorg", "v22", "v23_writeback", "v30_contracts", "v30_documents", "v30_finance", "v30_portal"]
failed=[]
for name in names:
    path=root/(name+"_test.py")
    if not path.exists():
        print("MISSING",path.name,flush=True);failed.append(name);continue
    result=subprocess.run([sys.executable,str(path)],capture_output=True,text=True,env=os.environ)
    Path("/tmp/taskman-"+name+".log").write_text(result.stdout+result.stderr)
    print(name, "PASS" if result.returncode==0 else "FAIL",flush=True)
    if result.returncode:
        print((result.stdout+result.stderr)[-2000:],flush=True);failed.append(name)
print("Failed:",failed,flush=True)
sys.exit(bool(failed))
