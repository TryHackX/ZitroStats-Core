"""Run with python tests/monitor_webhook_test.py: tools/climb_wr_webhook.py and tools/server_monitor.py without a
database, systemd, sendmail or network (the functions that reach them are replaced); the state files are in a
temporary directory."""
import json
from pathlib import Path
import re
import socket
import sys
import tempfile
import unittest
from unittest.mock import mock_open, patch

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

    def test_state_that_cannot_be_written_sends_nothing(self):
        self.run_hook()
        self.rows=[record(1),record(2)]
        with patch.object(webhook.os,'fsync',side_effect=OSError(28,'No space left on device')):
            for _ in range(3):
                self.assertEqual(self.run_hook(),1)
        self.assertEqual(self.sent,[])
        self.run_hook()
        self.assertEqual(self.sent,['map1','map2'])

    def test_damaged_state_starts_anew(self):
        self.run_hook()
        self.rows=[record(1),record(2)]
        for broken in ('','{"announced": [1]}'):
            self.state.write_text(broken,encoding='utf-8')
            self.assertEqual(self.run_hook(),0)
            self.assertEqual((self.sent,self.announced()),([],['1@1','2@1']))
            kept=list(self.state.parent.glob('announced.json.broken-*'))
            self.assertEqual([p.read_text(encoding='utf-8') for p in kept],[broken])
            kept[0].unlink()
        self.rows.append(record(3))
        self.run_hook()
        self.assertEqual(self.sent,['map3'])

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


class UnitStatesTests(unittest.TestCase):
    """What systemctl says of several units at once: every answer is {unit: its state}, a unit that is missing is not installed."""
    def ask(self,units,*answers):
        answers,slept=list(answers),[]
        def run(args,**kw):
            self.assertEqual(args[:3],['systemctl','show','--property=LoadState,ActiveState'])
            state=answers.pop(0)
            return type('Done',(),{'returncode':0,'stderr':'','stdout':'\n'.join('LoadState=%s\nActiveState=%s\n'%(
                ('loaded',state[u]) if u in state else ('not-found','inactive')) for u in args[3:])})()
        with patch.object(monitor.subprocess,'run',run),patch.object(monitor.time,'sleep',slept.append):
            return monitor.unit_states(units),slept

    def test_one_question_for_all(self):
        self.assertEqual(self.ask(['a','b','c','gone','d'],{'a':'active','b':'inactive','c':'failed','d':'reloading'}),
                         ({'a':True,'b':False,'c':False,'d':True},[]))
        self.assertEqual(self.ask([]),({},[]))

    def test_units_between_two_runs_share_one_wait(self):
        self.assertEqual(self.ask(['a','b','c'],{'a':'activating','b':'deactivating','c':'active'},{'a':'active','b':'failed'}),
                         ({'a':True,'b':False,'c':True},[monitor.RETRY_WAIT]))
        self.assertEqual(self.ask(['a'],{'a':'activating'},{'a':'activating'})[0],{'a':False})

    def test_an_answer_that_is_not_whole(self):
        done=type('Done',(),{'returncode':1,'stderr':'Failed to connect to bus\n','stdout':''})()
        with patch.object(monitor.subprocess,'run',lambda args,**kw:done):
            with self.assertRaisesRegex(monitor.Trouble,'Failed to connect to bus'):
                monitor.unit_states(['a'])


class DiskTests(unittest.TestCase):
    def test_a_mount_point_with_a_space_and_one_that_cannot_be_read(self):
        asked=[]
        def usage(mount):
            asked.append(mount)
            if mount=='/gone':
                raise OSError('Transport endpoint is not connected')
            return type('Usage',(),{'total':100,'free':4 if mount=='/media/My backup' else 50})()
        mounts='/dev/sda1 / ext4 rw 0 0\n/dev/sdc1 /gone ext4 rw 0 0\n/dev/sdb1 /media/My\\040backup ext4 rw 0 0\ntmpfs /run tmpfs rw 0 0\n'
        with patch.object(monitor,'open',mock_open(read_data=mounts),create=True),patch.object(monitor.shutil,'disk_usage',usage):
            self.assertEqual(list(monitor.disks(90)),['disk:/media/My backup'])
            self.assertEqual(asked,['/','/gone','/media/My backup'])
            # an alarm that stands is not over because the disk cannot be read
            self.assertIn('is not checked',monitor.disks(90,['disk:/gone'])['disk:/gone'])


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
                      'returncode':0,'stdout':'MainPID=7\nWorkingDirectory=%s\n'%self.game})())):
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


class UnsavedTests(unittest.TestCase):
    """The reason the library leaves in its log folder while it saves nothing."""
    def setUp(self):
        tmp=tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.game=Path(tmp.name)
        p=patch.object(monitor.subprocess,'run',lambda args,**kw:type('Done',(),{
            'returncode':0,'stdout':'WorkingDirectory=%s\n'%self.game})())
        p.start()
        self.addCleanup(p.stop)

    def put(self,name,data):
        (self.game/name).parent.mkdir(parents=True,exist_ok=True)
        (self.game/name).write_bytes(data)

    def test_nothing_is_said_when_the_library_saves(self):
        self.assertEqual(monitor.unsaved('soldat-climb'),'')
        self.put('logs/zitrostats/errors.log',b'x')
        self.assertEqual(monitor.unsaved('soldat-climb'),'')

    def test_the_default_folder_and_the_one_of_the_settings(self):
        self.put('logs/zitrostats/not-saved.txt',b'settings.ini cannot be read\r\n')
        self.assertEqual(monitor.unsaved('soldat-climb'),'settings.ini cannot be read')
        (self.game/'logs/zitrostats/not-saved.txt').unlink()
        self.put('scripts/ZitroStats-Core/settings.ini',b'[General]\r\n LogPath = my logs\\zs/ \r\nDataPath = x\r\n')
        self.put('scripts/Other/settings.ini',b'[X]\nLogPath =\n')
        self.assertEqual(monitor.unsaved('soldat-climb'),'')
        self.put('my logs/zs/not-saved.txt',b'[MySQL] Engine = mirr\xf3r is not local\nsecond line')
        self.assertEqual(monitor.unsaved('soldat-climb'),'[MySQL] Engine = mirr?r is not local\nsecond line')


class Uname:
    nodename='test'


class MonitorTests(unittest.TestCase):
    def setUp(self):
        tmp=tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.state=Path(tmp.name)/'state.json'
        self.spare=Path(tmp.name)/'run'/'state.json'
        self.full={}  # the alarms of the disks
        self.clients=['mariadb']  # the installed clients of the database
        self.fails=''  # what the client of the database says instead of an answer
        self.sent=True  # sendmail takes the mail
        self.units={}  # an installed unit: 'active' or 'stopped'; one that is not here is not installed
        self.age='1'   # minutes since the game data last reached the database
        self.af='5\t'  # the AntiFake worker: seconds since its last pass, the paused keys of the archive
        self.fl='x\t0\t-1'  # the fight log (7.12.0): the data directory, whether zs_fight_state exists, the table's count
        self.fl_limit='0'  # the sum of MaxSizeMB of the servers that have the log on or fights in it
        self.ports={}  # a game that sends its maps: (address, port)
        self.reasons={}  # a game whose library saves nothing: why
        self.asked=[]  # the questions to the database
        self.mails,self.bodies=[],[]
        for p in (patch.object(monitor,'unit_states',lambda units:{u:self.units[u]=='active' for u in units if u in self.units}),
                  patch.object(monitor,'disks',lambda limit,standing:dict(self.full)),
                  patch.object(monitor,'file_port',lambda unit:self.ports.get(unit)),
                  patch.object(monitor,'unsaved',lambda unit:self.reasons.get(unit,'')),
                  patch.object(monitor.time,'sleep',lambda s:None),
                  patch.object(monitor.shutil,'which',lambda name:name if name in self.clients else None),
                  patch.object(monitor.subprocess,'run',self.program),
                  patch.object(monitor,'SPARE_STATE',self.spare),
                  patch.object(monitor.os,'uname',Uname,create=True)):
            p.start()
            self.addCleanup(p.stop)

    def program(self,args,**kw):
        self.assertEqual(kw['timeout'],15)
        if args[0].endswith('sendmail'):
            head,body=kw['input'].split('\n\n',1)
            lines=head.splitlines()
            self.assertEqual((len(lines),lines[0]),(3,'To: root'),'a line break in the subject')
            if self.sent:
                self.mails.append(lines[1][len('Subject: '):])
                self.bodies.append(body)
            return type('Done',(),{'returncode':0 if self.sent else 75})()
        self.assertIn(args[0],self.clients)
        self.asked.append(args[4])
        if self.fails:
            return type('Done',(),{'returncode':1,'stdout':'','stderr':self.fails})()
        out=(self.af if 'afx_state' in args[4] else self.fl if '@@datadir' in args[4]
             else self.fl_limit if 'zs_fight_state WHERE' in args[4] else self.age)
        return type('Done',(),{'returncode':0,'stdout':out+'\n','stderr':''})()

    def main(self,*args):
        argv=['server_monitor.py','--state',str(self.state),'--pack-url','http://127.0.0.1:1/health']+list(args)
        with patch.object(sys,'argv',argv):
            return monitor.main()

    def run_monitor(self,*args):
        self.assertEqual(self.main(*args),0)
        return json.loads(self.state.read_text(encoding='utf-8'))

    def over(self,*args):
        """The second good run in a row: only now is an alarm over."""
        mails=list(self.mails)
        self.run_monitor(*args)
        self.assertEqual(self.mails,mails)
        return self.run_monitor(*args)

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
        self.assertEqual(self.over('--units','soldat-climb'),{})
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
        self.assertEqual(self.over(),{})
        self.assertEqual(self.mails[1:],['[test] cleared: unit:zitrostats-rotation-rscs'])

    def test_default_set_watches_the_installed_php(self):
        for unit in ('php8.5-fpm','php8.6-fpm'):
            self.units={'apache2':'active',unit:'stopped'}
            self.assertEqual(list(self.run_monitor()),['unit:'+unit])
            self.units={'apache2':'active',unit:'active'}
            self.assertEqual(self.over(),{})

    def test_php_that_was_replaced(self):
        self.units={'php8.5-fpm':'stopped','php8.6-fpm':'active'}
        self.assertIn('unit:php8.5-fpm',self.run_monitor())
        # removed: the other PHP of the default set does its work, so the alarm is over
        del self.units['php8.5-fpm']
        self.assertEqual(self.over(),{})
        self.assertEqual(self.mails[1:],['[test] cleared: unit:php8.5-fpm'])
        # but not when that PHP does not run, and not for a unit named in --units
        self.units={'php8.5-fpm':'stopped'}
        self.run_monitor()
        self.units={'php8.6-fpm':'stopped'}
        self.assertIn('unit:php8.5-fpm',self.run_monitor())
        self.units={'php8.6-fpm':'active'}
        self.assertIn('unit:php8.5-fpm',self.run_monitor('--units','php8.5-fpm,php8.6-fpm'))

    def test_forget_an_alarm(self):
        self.units={'zitrostats-pack':'stopped'}
        self.run_monitor()
        self.units={}
        self.older('unit:zitrostats-pack')
        self.run_monitor()
        self.assertIn('server_monitor.py --forget unit:zitrostats-pack)',self.bodies[-1])
        self.assertEqual(self.main('--forget','unit:nothing'),1)
        self.assertEqual(self.run_monitor('--forget','unit:zitrostats-pack'),{})
        self.assertEqual(self.run_monitor(),{})
        self.assertEqual(len(self.mails),2)

    def test_what_comes_and_goes_sends_one_mail(self):
        for run in range(12):
            self.units={'apache2':'active' if run%2 else 'stopped'}
            self.run_monitor('--units','apache2')
        self.assertEqual(self.mails,['[test] alarm: apache2 is not running'])
        # the last of them was good: with one more it is over
        self.assertEqual(self.run_monitor('--units','apache2'),{})
        self.assertEqual(self.mails[1:],['[test] cleared: unit:apache2'])
        self.assertNotIn('ok:',''.join(self.bodies))

    def test_full_disk_one_mail_in_twelve_hours(self):
        self.full={'disk:/':'/ is 97% full (2.0 GB free)'}
        for _ in range(5):
            self.run_monitor()
        self.assertEqual(self.mails,['[test] alarm: / is 97% full (2.0 GB free)'])
        self.older('disk:/')
        self.run_monitor()
        self.assertEqual(len(self.mails),2)

    def test_a_check_that_fails_keeps_no_mail_back(self):
        self.units={u:'active' for u in ('soldatserver','soldat-climb','zitrostats-antifake')}
        slow=monitor.Trouble('mariadb did not answer in 15 s')
        for check,name,key in (('unit_states','services','unit:soldat-climb'),('not_saving','saving','saves:soldat-climb'),
                               ('stale','statistics','data:1'),('fightlog','fight log','fightlog:size'),
                               ('antifake','AntiFake index','antifake:index'),('site_down','website','site'),
                               ('pack_down','archive server','pack'),('files_down','file ports','files:soldat-climb')):
            for error,words in ((slow,'mariadb did not answer in 15 s'),(ValueError(),'ValueError')):
                with self.subTest(check=check,error=words),patch.object(monitor,check,side_effect=error):
                    self.full={'disk:/':'/ is 97% full (2.0 GB free)'}
                    self.mails,self.bodies=[],[]
                    # an old alarm of this check stands
                    self.state.write_text(json.dumps({key:0}),encoding='utf-8')
                    state=self.run_monitor(*(['--site','https://site.invalid/'] if check=='site_down' else []))
                    self.assertEqual(sorted(state),sorted(['disk:/','check:'+name,key]))
                    self.assertEqual(len(self.mails),1)
                    self.assertIn('- / is 97% full',self.bodies[0])
                    self.assertIn('- the check of the %s does not work: %s\n'%(name,words),self.bodies[0])
        # the disks themselves
        self.full={}
        self.state.unlink()
        with patch.object(monitor,'disks',side_effect=PermissionError('no')):
            self.units={'apache2':'stopped'}
            self.assertEqual(sorted(self.run_monitor()),['check:disks','unit:apache2'])

    def test_slow_machine_still_sends_the_mail(self):
        self.units={u:'active' for u in ('soldatserver','soldat-climb','zitrostats-pack','zitrostats-antifake')}
        self.age,self.af='40','720\t'
        clock=[0.0]
        def wait(seconds):
            clock[0]+=seconds
        def silent(address,timeout):
            wait(timeout)
            raise OSError('timed out')
        with patch.object(monitor.time,'monotonic',lambda:clock[0]),patch.object(monitor.time,'sleep',wait),\
                patch.object(monitor.urllib.request,'urlopen',silent),patch.object(monitor.socket,'create_connection',silent):
            self.ports={'soldatserver':('127.0.0.1',1),'soldat-climb':('127.0.0.1',2)}
            # website, archive server and both games silent at once: every check still has its turn
            state=self.run_monitor('--site','https://site.invalid/')
            self.assertEqual(sorted(state),['antifake:index','data:1','data:2','files:soldat-climb','files:soldatserver','pack','site'])
            self.assertLess(clock[0],monitor.TIME_FOR_CHECKS)
            # nothing is started after the time for the checks, and the mail goes out all the same
            self.mails.clear()
            self.state.unlink()
            with patch.object(monitor,'stale',lambda *a:wait(200) or {'data:1':'old'}):
                state=self.run_monitor('--site','https://site.invalid/')
            self.assertEqual(sorted(state),['check:AntiFake index','check:archive server','check:fight log','check:file ports','check:website','data:1'])
            self.assertEqual(len(self.mails),1)

    def test_a_program_that_hangs(self):
        def hangs(args,timeout,**kw):
            raise monitor.subprocess.TimeoutExpired(args,timeout)
        with patch.object(monitor.subprocess,'run',hangs):
            with self.assertRaisesRegex(monitor.Trouble,'mariadb did not answer in 15 s'):
                monitor.ask('soldat_stats','SELECT 1')
            # sendmail too: the program ends with an error, and the next run tries again
            self.full={'disk:/':'full'}
            self.assertEqual(self.main('--database','','--af-database',''),1)
        self.assertGreater(self.run_monitor()['disk:/'],0)
        self.assertEqual(self.mails,['[test] alarm: full'])

    def test_mail_that_does_not_go_out(self):
        self.units,self.sent={'apache2':'stopped'},False
        self.assertEqual(self.main('--units','apache2'),1)
        self.assertEqual(json.loads(self.state.read_text(encoding='utf-8')),{})
        self.sent=True
        self.assertIn('unit:apache2',self.run_monitor('--units','apache2'))

    def test_state_that_cannot_be_written(self):
        self.full={'disk:/':'/ is 100% full (0.0 GB free)'}
        place=self.state
        self.state=place.parent/'no folder'/'state.json'
        self.state.parent.write_text('a file where the folder should be',encoding='utf-8')
        for _ in range(3):
            self.assertEqual(self.main(),1)
        self.assertEqual(len(self.mails),1)
        self.assertIn('disk:/',json.loads(self.spare.read_text(encoding='utf-8')))
        # the place can be written again: what the spare file knew stays, the file goes
        self.state=place
        self.assertIn('disk:/',self.run_monitor())
        self.assertFalse(self.spare.exists())
        self.assertEqual(len(self.mails),1)
        with patch.object(Path,'replace',side_effect=OSError('full')):
            self.assertEqual(self.main(),1)
        self.assertEqual(list(place.parent.glob('**/*.tmp')),[])

    def test_games_of_another_server(self):
        self.units={'apache2':'active','soldat':'active','soldatserver':'active'}
        self.age='40'
        self.assertEqual(list(self.run_monitor('--games','soldat=1')),['data:1'])
        self.assertEqual([q for q in self.asked if 'zs_server ' in q],['SELECT TIMESTAMPDIFF(MINUTE, updated_at, NOW()) FROM zs_server WHERE server_id = 1'])
        # a unit named there belongs to the default set
        self.units['soldat']='stopped'
        self.assertEqual(sorted(self.run_monitor('--games','soldat=1')),['data:1','unit:soldat'])
        for wrong in ('soldat','soldat=one','=1'):
            with self.subTest(wrong),self.assertRaises(SystemExit),patch('sys.stderr'):
                self.main('--games',wrong)

    def test_without_a_database(self):
        self.units={u:'active' for u in ('soldatserver','soldat-climb','zitrostats-antifake')}
        self.clients=[]
        self.assertEqual(self.run_monitor('--database','','--af-database',''),{})
        self.assertEqual(self.asked,[])

    def test_client_of_the_database_and_its_error(self):
        self.units={'soldat-climb':'active'}
        self.fails='mysql: Deprecated program name.\nIt will be removed.\n\nERROR 2002 (HY000): Can\'t connect to local server through socket\n'
        for clients in (['mysql'],['mariadb'],['mysql','mariadb']):
            self.clients=clients
            self.mails.clear()
            self.state.unlink(missing_ok=True)
            self.run_monitor()
            self.assertIn('(soldat-climb) cannot be read: ERROR 2002 (HY000): Can\'t connect',self.mails[0])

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
        self.assertEqual(self.over('--units','apache2'),{})
        self.assertEqual(self.mails[1:],['[test] cleared: data:1'])

    def test_a_game_that_saves_nothing(self):
        self.units={'soldat-climb':'active','soldatserver':'active'}
        self.reasons={'soldat-climb':'settings.ini cannot be read'}
        # at once and with the reason, also where the statistics are in files
        files=('--units','soldatserver','--database','','--af-database','')
        self.assertEqual(list(self.run_monitor(*files)),['saves:soldat-climb'])
        self.assertEqual(self.mails,['[test] alarm: soldat-climb saves nothing: settings.ini cannot be read'])
        # stopped to correct it: not over before it runs and saves
        self.units['soldat-climb'],self.reasons='stopped',{}
        self.assertEqual(list(self.run_monitor(*files)),['saves:soldat-climb'])
        self.units['soldat-climb']='active'
        self.assertEqual(self.over(*files),{})
        self.assertEqual(self.mails[1:],['[test] cleared: saves:soldat-climb'])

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
            self.assertEqual(self.over(),{})
        self.assertIn('cleared',self.mails[-1])

    def test_antifake_index_standing_and_archive_paused(self):
        # measured only while the worker's unit is installed and runs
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
        self.assertEqual(self.over('--units','apache2'),{})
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
        self.assertNotIn('fightlog:size',self.over('--units','apache2'))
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


class UnitFilesTests(unittest.TestCase):
    def test_examples_name_what_there_is(self):
        """tools/*.service: the program is beside it and knows the options, a timer starts it, and the monitor has more
        time than its checks may take."""
        tools=Path(__file__).resolve().parents[1]/'tools'
        units=sorted(tools.glob('*.service'))
        self.assertEqual([u.stem for u in units],['zitrostats-monitor','zitrostats-wr-webhook'])
        for unit in units:
            with self.subTest(unit=unit.name):
                text=unit.read_text('utf-8')
                self.assertNotIn('\r',text)
                program,options=re.search(r'\nExecStart=/usr/bin/python3 /opt/zitrostats/tools/(\S+)(.*)\n',text).groups()
                source=(tools/program).read_text('utf-8')
                for option in re.findall(r' (--[a-z-]+)',options):
                    self.assertIn("add_argument('%s'"%option,source)
                self.assertGreater(int(re.search(r'\nTimeoutStartSec=(\d+)\n',text)[1]),
                                   monitor.TIME_FOR_CHECKS+60 if program=='server_monitor.py' else 60)
                timer=(tools/(unit.stem+'.timer')).read_text('utf-8')
                self.assertIn('\nWantedBy=timers.target\n',timer)
                self.assertRegex(timer,r'\nOnUnitActiveSec=\d+min\n')


if __name__=='__main__':
    unittest.main()
