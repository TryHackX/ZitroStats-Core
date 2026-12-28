"""Run with python tests/monitor_webhook_test.py: tools/climb_wr_webhook.py and tools/server_monitor.py without a
database, systemd, sendmail or network (the functions that reach them are replaced); the state files are in a
temporary directory."""
import json
from pathlib import Path
import socket
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'tools'))
import climb_wr_webhook as webhook
import server_monitor as monitor


def record(run,server=1):
    return {'run':run,'server':server,'map':'map%d'%run,'mode':'pure','player':'P%d'%run,'ms':61000,'ticks':3660,'prev':0}


class Stopped(BaseException):
    """The process stopped from outside (the timeout of its unit, a restart): nothing in the script catches it."""


class WebhookTests(unittest.TestCase):
    def setUp(self):
        tmp=tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.dir=Path(tmp.name)
        self.config=self.dir/'wr-webhook.json'
        self.config.write_text(json.dumps({'url':'https://hook.invalid/x','servers':[1]}),encoding='utf-8')
        self.state=self.dir/'state'/'announced.json'
        self.rows=[]
        self.sent=[]
        self.keys=[]
        for p in (patch.object(webhook,'records',lambda database,servers:list(self.rows)),patch('time.sleep',lambda s:None)):
            p.start()
            self.addCleanup(p.stop)

    def accept(self,url,payload,key=None):
        self.sent.append(payload['content'].split(' ')[3])
        self.keys.append(key)
        return True

    def run_hook(self,post=None):
        argv=['climb_wr_webhook.py','--config',str(self.config),'--state',str(self.state)]
        with patch.object(webhook,'post',post or self.accept),patch.object(sys,'argv',argv):
            return webhook.main()

    def announced(self):
        return sorted(json.loads(self.state.read_text(encoding='utf-8'))['announced'])

    def test_first_run_remembers_and_sends_nothing(self):
        self.rows=[record(1),record(2)]
        self.assertEqual(self.run_hook(),0)
        self.assertEqual(self.sent,[])
        self.assertEqual(self.announced(),['1@1','2@1'])

    def test_stopped_batch_sends_each_record_once(self):
        self.run_hook()
        self.rows=[record(1),record(2),record(3)]
        calls=[]

        def stopped_at_second(url,payload,key=None):
            calls.append(payload)
            if len(calls)==2:
                raise Stopped()
            return self.accept(url,payload,key)
        with self.assertRaises(Stopped):
            self.run_hook(stopped_at_second)
        # the record the webhook took is kept although the run never reached its end
        self.assertEqual(self.announced(),['1@1'])
        self.run_hook()
        self.assertEqual(self.sent,['map1','map2','map3'])
        self.assertEqual(self.announced(),['1@1','2@1','3@1'])
        self.run_hook()
        self.assertEqual(self.sent,['map1','map2','map3'])

    def test_refused_post_ends_the_batch_and_is_tried_again(self):
        self.run_hook()
        self.rows=[record(1),record(2),record(3)]
        self.run_hook(lambda url,payload,key=None:self.accept(url,payload,key) if 'map1' in payload['content'] else False)
        self.assertEqual(self.announced(),['1@1'])
        self.run_hook()
        self.assertEqual(self.sent,['map1','map2','map3'])

    def test_idempotency_key_only_when_asked(self):
        self.run_hook()
        self.rows=[record(4)]
        self.run_hook()
        self.config.write_text(json.dumps({'url':'https://hook.invalid/x','servers':[1],'idempotency':True}),encoding='utf-8')
        self.rows=[record(4),record(5,2)]
        self.run_hook()
        self.assertEqual(self.keys,[None,'zitrostats-wr-5@2'])
        seen=[]

        class Answer:
            status=204
            def __enter__(self): return self
            def __exit__(self,*a): return False
        with patch.object(webhook.urllib.request,'urlopen',lambda req,timeout:seen.append(req) or Answer()):
            self.assertTrue(webhook.post('https://hook.invalid/x',{'content':'x'},'zitrostats-wr-5@2'))
            self.assertTrue(webhook.post('https://hook.invalid/x',{'content':'x'}))
        self.assertEqual(seen[0].get_header('Idempotency-key'),'zitrostats-wr-5@2')
        self.assertIsNone(seen[1].get_header('Idempotency-key'))


class ActiveTests(unittest.TestCase):
    def ask(self,*states):
        states,slept=list(states),[]
        def run(args,**kw):
            state=states.pop(0)
            return type('Done',(),{'returncode':0 if state=='active' else 3,'stdout':state+'\n'})()
        with patch.object(monitor.subprocess,'run',run),patch.object(monitor.time,'sleep',slept.append):
            return monitor.active('zitrostats-mail'),slept,states

    def test_running_unit_is_asked_once(self):
        self.assertEqual(self.ask('active'),(True,[],[]))

    def test_unit_between_two_runs_is_asked_again(self):
        self.assertEqual(self.ask('activating','active'),(True,[monitor.RESTART_WAIT],[]))
        self.assertEqual(self.ask('deactivating','active'),(True,[monitor.RESTART_WAIT],[]))

    def test_unit_that_does_not_come_back_is_down(self):
        self.assertFalse(self.ask('activating','activating')[0])
        self.assertFalse(self.ask('activating','failed')[0])

    def test_stopped_unit_is_down_at_once(self):
        self.assertEqual(self.ask('inactive','active'),(False,[],['active']))
        self.assertEqual(self.ask('failed','active'),(False,[],['active']))


class FilePortTests(unittest.TestCase):
    """The port on which a game sends its maps: read from the unit, soldat.ini and the options of the running server."""
    def setUp(self):
        tmp=tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.game=Path(tmp.name)
        (self.game/'7').mkdir()
        self.cmdline('soldatserver','-safe','0')
        real=Path
        for p in (patch.object(monitor,'Path',lambda first,*rest:real(self.game if first=='/proc' else first,*rest)),
                  patch.object(monitor.subprocess,'run',lambda args,**kw:type('Done',(),{
                      'stdout':'MainPID=7\nWorkingDirectory=%s\n'%self.game})())):
            p.start()
            self.addCleanup(p.stop)

    def cmdline(self,*args):
        (self.game/'7'/'cmdline').write_bytes(''.join(a+'\0' for a in args).encode())

    def ini(self,text):
        (self.game/'soldat.ini').write_text('[NETWORK]\n'+text,encoding='latin-1',newline='\r\n')
        return monitor.file_port('soldat-climb')

    def test_port_of_the_game_and_ten(self):
        self.assertEqual(self.ini('Port=23076\nMax_Players=16\nAllow_Download=1\n'),('127.0.0.1',23086))
        self.assertEqual(self.ini('Port = 23073 ; the usual one\n'),('127.0.0.1',23083))

    def test_a_game_that_sends_nothing(self):
        self.assertIsNone(self.ini('Port=23076\nAllow_Download=0\n'))
        self.assertIsNone(self.ini('Admin_Port=23076\n'))
        (self.game/'soldat.ini').unlink()
        self.assertIsNone(monitor.file_port('soldat-climb'))

    def test_options_of_the_running_server_win(self):
        self.cmdline('soldatserver','-b','10.0.0.7','-p','24000')
        self.assertEqual(self.ini('Port=23076\n'),('10.0.0.7',24010))


class Uname:
    nodename='test'


class MonitorTests(unittest.TestCase):
    def setUp(self):
        tmp=tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.state=Path(tmp.name)/'state.json'
        self.units={}  # an installed unit: 'active' or 'stopped'; one that is not here is not installed
        self.age='1'   # minutes since the game data last reached the database
        self.af='5\t'  # the AntiFake worker: seconds since its last pass, the paused keys of the archive
        self.fl='x\t0\t-1'  # the fight log (7.12.0): the data directory, whether zs_fight_state exists, the table's count
        self.fl_limit='0'  # the sum of MaxSizeMB of the servers that have the log on or fights in it
        self.ports={}  # a game that sends its maps: (address, port)
        self.mails=[]
        for p in (patch.object(monitor,'exists',lambda unit:unit in self.units),
                  patch.object(monitor,'active',lambda unit:self.units.get(unit)=='active'),
                  patch.object(monitor,'disks',lambda limit:{}),
                  patch.object(monitor,'file_port',lambda unit:self.ports.get(unit)),
                  patch.object(monitor.time,'sleep',lambda s:None),
                  patch.object(monitor,'mail',self.mail),
                  patch.object(monitor.subprocess,'run',self.mysql),
                  patch.object(monitor.os,'uname',Uname,create=True)):
            p.start()
            self.addCleanup(p.stop)

    def mail(self,subject,body,dry):
        self.mails.append(subject)
        return True

    def mysql(self,args,**kw):
        self.assertEqual(args[0],'mysql')
        out=(self.af if 'afx_state' in args[4] else self.fl if '@@datadir' in args[4]
             else self.fl_limit if 'zs_fight_state WHERE' in args[4] else self.age)
        return type('Done',(),{'returncode':0,'stdout':out+'\n','stderr':''})()

    def run_monitor(self,*args):
        argv=['server_monitor.py','--state',str(self.state),'--pack-url','http://127.0.0.1:1/health']+list(args)
        with patch.object(sys,'argv',argv):
            self.assertEqual(monitor.main(),0)
        return json.loads(self.state.read_text(encoding='utf-8'))

    def older(self,key):
        """The last mail of an alarm longer ago than --repeat."""
        state=json.loads(self.state.read_text(encoding='utf-8'))
        state[key]=0
        self.state.write_text(json.dumps(state),encoding='utf-8')

    def test_named_unit_stopped_then_gone_then_running(self):
        self.units={'soldat-climb':'stopped'}
        self.assertIn('unit:soldat-climb',self.run_monitor('--units','soldat-climb'))
        self.assertEqual(self.mails,['[test] alarm: soldat-climb is not running'])
        # the unit file is removed: no mail that the alarm is over, the alarm stays
        self.units={}
        self.assertIn('unit:soldat-climb',self.run_monitor('--units','soldat-climb'))
        self.assertEqual(len(self.mails),1)
        self.older('unit:soldat-climb')
        self.run_monitor('--units','soldat-climb')
        self.assertEqual(self.mails[1:],['[test] alarm: soldat-climb is not installed'])
        # it runs again: now it is over
        self.units={'soldat-climb':'active'}
        self.assertNotIn('unit:soldat-climb',self.run_monitor('--units','soldat-climb'))
        self.assertEqual(self.mails[2:],['[test] cleared: unit:soldat-climb'])

    def test_named_unit_never_installed_is_an_alarm(self):
        self.assertIn('unit:soldat-clmb',self.run_monitor('--units','soldat-clmb'))
        self.assertEqual(self.mails,['[test] alarm: soldat-clmb is not installed'])

    def test_default_set_skips_units_that_are_not_installed(self):
        self.units={'apache2':'active'}
        self.assertEqual(self.run_monitor(),{})
        self.assertEqual(self.mails,[])
        # one of the set that was down and then went away keeps its alarm until it runs
        self.units={'apache2':'active','zitrostats-rotation-rscs':'stopped'}
        self.assertIn('unit:zitrostats-rotation-rscs',self.run_monitor())
        self.units={'apache2':'active'}
        self.assertIn('unit:zitrostats-rotation-rscs',self.run_monitor())
        self.assertEqual(self.mails,['[test] alarm: zitrostats-rotation-rscs is not running'])
        self.units={'apache2':'active','zitrostats-rotation-rscs':'active'}
        self.assertEqual(self.run_monitor(),{})
        self.assertEqual(self.mails[1:],['[test] cleared: unit:zitrostats-rotation-rscs'])

    def test_default_set_watches_the_installed_php(self):
        for unit in ('php8.5-fpm','php8.6-fpm'):
            self.units={'apache2':'active',unit:'stopped'}
            self.assertEqual(list(self.run_monitor()),['unit:'+unit])
            self.units={'apache2':'active',unit:'active'}
            self.assertEqual(self.run_monitor(),{})

    def test_data_alarm_is_not_over_while_its_game_is_gone(self):
        self.units={'apache2':'active','soldat-climb':'active'}
        self.age='40'
        self.assertIn('data:1',self.run_monitor('--units','apache2'))
        self.assertEqual(self.mails,['[test] alarm: the statistics of server 1 (soldat-climb) last reached the database 40 min ago'])
        self.units={'apache2':'active'}  # the game's unit is removed (it is not among the named units)
        self.assertIn('data:1',self.run_monitor('--units','apache2'))
        self.assertEqual(len(self.mails),1)
        self.units={'apache2':'active','soldat-climb':'active'}
        self.age='1'
        self.assertEqual(self.run_monitor('--units','apache2'),{})
        self.assertEqual(self.mails[1:],['[test] cleared: data:1'])

    def test_file_port_of_a_game_answers_or_not(self):
        with socket.socket() as game:
            game.bind(('127.0.0.1',0))
            game.listen(4)
            self.ports['soldat-climb']=game.getsockname()
            self.units['soldat-climb']='active'
            self.assertEqual(self.run_monitor(),{})
        # nobody listens there any more
        self.assertEqual(list(self.run_monitor()),['files:soldat-climb'])
        self.assertIn('alarm: soldat-climb does not send maps',self.mails[-1])
        # the game stopped: the alarm is not over, only its unit is an alarm of its own
        self.units['soldat-climb']='stopped'
        self.assertEqual(sorted(self.run_monitor()),['files:soldat-climb','unit:soldat-climb'])
        with socket.socket() as game:
            game.bind(('127.0.0.1',0))
            game.listen(4)
            self.ports['soldat-climb']=game.getsockname()
            self.units['soldat-climb']='active'
            self.assertEqual(self.run_monitor(),{})
        self.assertIn('cleared',self.mails[-1])

    def test_antifake_index_standing_and_archive_paused(self):
        # 7.10.0: measured only while the worker's unit is installed and runs
        self.units={'apache2':'active'}
        self.af='4000\tpause_source'
        self.assertEqual(self.run_monitor('--units','apache2'),{})
        self.units={'apache2':'active','zitrostats-antifake':'active'}
        self.af='5\t'
        self.assertEqual(self.run_monitor('--units','apache2'),{})
        # no pass for 12 minutes, and the archive waits for a consent
        self.af='720\tpause_retention,pause_source'
        state=self.run_monitor('--units','apache2')
        self.assertIn('antifake:index',state)
        self.assertIn('antifake:archive',state)
        self.assertEqual(len(self.mails),1)
        self.assertTrue(self.mails[0].startswith('[test] alarm: the AntiFake index has not moved for 12 min'),self.mails[0])
        # the unit stops: the alarms stand until it can be checked again
        self.units={'apache2':'active','zitrostats-antifake':'stopped'}
        state=self.run_monitor('--units','apache2')
        self.assertIn('antifake:index',state)
        self.assertIn('antifake:archive',state)
        self.assertEqual(len(self.mails),1)
        self.units={'apache2':'active','zitrostats-antifake':'active'}
        self.af='3\t'
        self.assertEqual(self.run_monitor('--units','apache2'),{})
        self.assertEqual(self.mails[1:],['[test] cleared: antifake:index, antifake:archive'])

    def test_antifake_index_never_built_or_unreadable(self):
        self.units={'zitrostats-antifake':'active'}
        self.af='-1\t'
        self.assertIn('antifake:index',self.run_monitor('--units','zitrostats-antifake'))
        self.assertEqual(self.mails,['[test] alarm: the AntiFake index was never built (no pass of zitrostats-antifake yet)'])
        self.af='garbage'
        self.older('antifake:index')
        self.run_monitor('--units','zitrostats-antifake')
        self.assertTrue(self.mails[1].startswith('[test] alarm: the AntiFake index cannot be read'),self.mails[1])

    def test_fight_log_file_above_one_and_a_half_limits(self):
        self.units={'apache2':'active'}
        tmp=tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        table=Path(tmp.name)/'soldat_stats'/'zs_fights.ibd'
        table.parent.mkdir()
        table.write_bytes(b'\0'*(3*1048576+1))
        self.fl=tmp.name+'\t1\t1000'  # the database counts 1000 bytes: the file is what is measured
        self.fl_limit='2'
        self.assertIn('fightlog:size',self.run_monitor('--units','apache2'))
        self.assertEqual(len(self.mails),1)
        self.assertTrue(self.mails[0].startswith('[test] alarm: the fight log takes 3 MB (its file), more than 1.5 x its limit of 2 MB '
                                                 '(MaxSizeMB): is the trimming working'),self.mails[0])
        self.fl_limit='3'  # MaxSizeMB raised: below 4.5 MB
        self.assertNotIn('fightlog:size',self.run_monitor('--units','apache2'))
        self.assertEqual(self.mails[1],'[test] cleared: fightlog:size')
        table.unlink()  # no file to read (not root, or no file per table): the database's count
        self.fl=tmp.name+'\t1\t%d'%(5*1048576)
        self.assertIn('fightlog:size',self.run_monitor('--units','apache2'))
        self.assertIn('takes 5 MB (the count of the database)',self.mails[2])

    def test_fight_log_off_absent_or_unreadable(self):
        self.units={'apache2':'active'}
        self.fl='x\t1\t%d'%(900*1048576)
        self.fl_limit='0'  # every server off and empty: nothing measured
        self.assertNotIn('fightlog:size',self.run_monitor('--units','apache2'))
        self.fl='x\t0\t-1'  # no fight log in the database
        self.assertNotIn('fightlog:size',self.run_monitor('--units','apache2'))
        self.fl='garbage'
        self.assertIn('fightlog:size',self.run_monitor('--units','apache2'))
        self.assertEqual(self.mails,['[test] alarm: the size of the fight log cannot be read: no answer'])


if __name__=='__main__':
    unittest.main()
