"""Run with python tests/monitor_webhook_test.py: tools/climb_wr_webhook.py and tools/server_monitor.py without a
database, systemd, sendmail or network (the functions that reach them are replaced); the state files are in a
temporary directory."""
import json
from pathlib import Path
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
        self.mails=[]
        for p in (patch.object(monitor,'exists',lambda unit:unit in self.units),
                  patch.object(monitor,'active',lambda unit:self.units.get(unit)=='active'),
                  patch.object(monitor,'disks',lambda limit:{}),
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
        out=self.af if 'afx_state' in args[4] else self.age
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


if __name__=='__main__':
    unittest.main()
