"""Ledger 1001 / COA 101, separate from the supplier snapshot and MOCK transactions."""
from decimal import Decimal, localcontext
from pathlib import Path

SQL = Path(__file__).resolve().parents[4]/"oracle-scripts/dev_invoice_workflow/20_test_accounting.sql"
DIGEST = "cd9f19f70ec019af6a2178a77eef129e10b9a45d4b111e6c73962464098900ca"
ORDER = ("ledger","segments","periods","descriptions","terms","projects","ageing","activity","interface","combinations")
SETS = [1009915,1009916,1009917,1009918,1009919,1009920,1009950,1009921]


def extract(cursor, db, run, queries, publish, history, events, failed):
    sql = queries(SQL, DIGEST, ORDER)
    cursor.arraysize = 1000

    def stage(name, **binds):
        run["stage"] = name
        print("Reading", name, flush=True)
        publish(history, [run]+events[:29])
        if ":org" in sql[name]:
            binds["org"] = run["org"]
        cursor.execute(sql[name], **binds)
        return cursor

    ledger = list(stage("ledger"))
    if len(ledger)!=1 or ledger[0][:4]!=(run["org"],1001,101,"INR"):
        raise failed("Unexpected ledger")
    run["asof"] = ledger[0][4]
    if list(stage("segments")) != [(i,"SEGMENT"+str(i),v) for i,v in enumerate(SETS,1)]:
        raise failed("Unexpected flexfield configuration")

    db.execute("create table periods(app integer, name text, start text, end text, status text, adjustment text, primary key(app,name))")
    db.executemany("insert into periods values(?,?,?,?,?,?)",stage("periods"))
    if db.execute("select count(distinct app) from periods where adjustment='N'").fetchone()[0]!=2:
        raise failed("Missing calendar")
    db.execute("create table descriptions(control text,account text,label text,enabled text,summary text,start text,end text)")
    db.executemany("insert into descriptions values(?,?,?,?,?,?,?)",stage("descriptions"))
    db.execute("create index natural_account on descriptions(control,account)")
    db.execute("create table terms(id integer primary key,name text,start text,end text)")
    db.executemany("insert into terms values(?,?,?,?)",stage("terms"))
    if not db.execute("select 1 from terms limit 1").fetchone():
        raise failed("Empty payment terms")
    db.execute("create table projects(job text primary key,label text,enabled text,summary text,start text,end text)")
    db.executemany("insert into projects values(?,?,?,?,?,?)",stage("projects"))
    if not db.execute("select 1 from projects limit 1").fetchone():
        raise failed("Empty project value set")
    db.execute("create table ageing(currency text,band integer,n integer,balance text,held integer,fractional integer,credits text,earliest text,latest text,invoice text,changed text,primary key(currency,band))")
    db.executemany("insert into ageing values(?,?,?,?,?,?,?,?,?,?,?)",stage("ageing",asof=run["asof"]))
    with localcontext() as ctx:
        ctx.prec=80
        for currency, in db.execute("select distinct currency from ageing"):
            amounts={k:(n,Decimal(b),h,f,Decimal(c)) for k,n,b,h,f,c in db.execute("select band,n,balance,held,fractional,credits from ageing where currency=?",(currency,))}
            total=amounts.pop(0)
            if not amounts or total!=tuple(map(sum,zip(*amounts.values()))):
                raise failed("Unbalanced ageing")
    db.execute("create table activity(month text,currency text,n integer,amount text,paid integer,partial integer,primary key(month,currency))")
    db.executemany("insert into activity values(?,?,?,?,?,?)",stage("activity",asof=run["asof"]))
    db.execute("create table interface(status text primary key,n integer)")
    db.executemany("insert into interface values(?,?)",stage("interface"))
    db.execute("""create table combinations(ccid integer primary key, company text, job text, sub text,
       zone text,division text,control text,account text,future text,enabled text,summary text,posting text,
       start text,end text,kind text)""")
    stage("combinations")
    n=0
    while True:
        rows=cursor.fetchmany(5000)
        if not rows:
            break
        db.executemany("insert into combinations values(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",rows)
        n+=len(rows)
        if n%250000==0:
            print(n, "combinations",flush=True)
            run["counts"]["combinations"]=n
            publish(history,[run]+events[:29])
    if not n:
        raise failed("Empty chart")
    run["stage"]="index"
    db.execute("create index by_job on combinations(job,account,ccid)")
    db.execute("create index by_account on combinations(account,ccid)")
    db.execute("create table jobs as select job,count(*) n from combinations group by job")
    for name in ("periods","descriptions","combinations","jobs"):
        run["counts"][name]=db.execute("select count(*) from "+name).fetchone()[0]
