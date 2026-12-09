"""Official-schema modern wire validation plus a real legacy SDK subprocess."""
import asyncio,json,os,shutil,subprocess
from pathlib import Path
from jsonschema import Draft202012Validator
from mcp import ClientSession,StdioServerParameters
from mcp.client.stdio import stdio_client
ROOT=Path(__file__).resolve().parents[1]
PHP=shutil.which('php')
FIXTURE=str(ROOT/'tests/mcp_stdio_fixture.php')
SCHEMA=json.loads((ROOT/'tests/fixtures/mcp-2026-07-28.schema.json').read_text())

def validate(name,value):
    Draft202012Validator({'$ref':'#/$defs/'+name,**SCHEMA}).validate(value)

metadata={'io.modelcontextprotocol/protocolVersion':'2026-07-28','io.modelcontextprotocol/clientCapabilities':{},'io.modelcontextprotocol/clientInfo':{'name':'CI-modern','version':'1.0'}}
requests=[{'jsonrpc':'2.0','id':1,'method':'server/discover','params':{'_meta':metadata}},
          {'jsonrpc':'2.0','id':2,'method':'tools/list','params':{'_meta':metadata}},
          {'jsonrpc':'2.0','id':3,'method':'tools/call','params':{'_meta':metadata,'name':'evo_site_info','arguments':{}}},
          {'jsonrpc':'2.0','method':'notifications/initialized'}]
completed=subprocess.run([PHP,FIXTURE],input='\n'.join(json.dumps(r) for r in requests)+'\n{\n',text=True,capture_output=True,check=True,env=os.environ)
lines=[json.loads(line) for line in completed.stdout.splitlines()]
assert len(lines)==4, 'stdout must contain only three JSON-RPC replies; notifications receive none'
for reply in lines[:3]: validate('JSONRPCResponse',reply)
validate('JSONRPCErrorResponse',lines[3]);assert lines[3]['error']['code']==-32700
validate('DiscoverResult',lines[0]['result'])
validate('ListToolsResult',lines[1]['result'])
validate('CallToolResult',lines[2]['result'])
for tool in lines[1]['result']['tools']:
    Draft202012Validator.check_schema(tool['inputSchema']);Draft202012Validator.check_schema(tool['outputSchema'])
assert len(lines[1]['result']['tools'])==15

async def legacy():
    params=StdioServerParameters(command=PHP,args=[FIXTURE],env=os.environ.copy())
    async with stdio_client(params) as (read,write):
        async with ClientSession(read,write) as session:
            initialized=await session.initialize()
            assert initialized.protocolVersion in ['2025-06-18','2025-11-25']
            tools=await session.list_tools();assert len(tools.tools)==15
            create={'operation_id':'ci-sdk-create-20261209','fields':{'parent':0,'pagetitle':'SDK CI draft','alias':'ci-sdk-native-resource'}}
            result=await session.call_tool('evo_create_resource',create)
            assert not result.isError
            value=result.structuredContent['data']; assert value['applied'] and not value['resource']['published']
            repeat=await session.call_tool('evo_create_resource',create)
            assert repeat.structuredContent==result.structuredContent
            schema=next(t.outputSchema for t in tools.tools if t.name=='evo_create_resource')
            Draft202012Validator(schema).validate(result.structuredContent)
            read=await session.call_tool('evo_get_resource',{'id':value['resource']['id']})
            assert not read.isError and len(read.structuredContent['data']['version'])==64
asyncio.run(legacy())
print('PASS MCP official 2026-07-28 wire schemas, 15 input/output schemas and legacy SDK STDIO mutation/retry')
