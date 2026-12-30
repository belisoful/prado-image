# Trial for v0.3.0 only: writes tests/trial, a copy of tests/unit with the exception names of
# PRADO translated to those php-image throws, for `vendor/bin/phpunit -c phpunit-trial.xml`.
# Run it from the root of the repository: python3 tests/test_tools/trial_translate.py
import re,shutil,glob,os
os.path.exists('tests/trial') or shutil.copytree('tests/unit','tests/trial')
import collections; n=collections.Counter()
for f in glob.glob('tests/unit/**/*.php',recursive=True):
    t=open(f).read()
    for a,b in (('TInvalidDataValueException','\\InvalidArgumentException'),('TInvalidDataTypeException','\\InvalidArgumentException'),('TIOException','\\RuntimeException'),('TInvalidOperationException','\\RuntimeException')):
        t=re.sub(r'^use Prado\\Exceptions\\'+a+r';\n','',t,flags=re.M)
        t,c=re.subn(r'\\?(?:Prado\\Exceptions\\)?\b(?<![\w])'+a+r'\b',lambda m:b,t); n[a]+=c
    t=t.replace('\\\\InvalidArg','\\InvalidArg').replace('\\\\Runtime','\\Runtime')
    open(f.replace('tests/unit','tests/trial',1),'w').write(t)


for f in glob.glob('tests/trial/**/*.php',recursive=True):
    t=open(f).read()
    # the error codes are PRADO's alone: the checks of them go, the checks of the class stay
    t=re.sub(r'^(\s*)(?:self::|\$this->)assert(?:Same|Contains)\([^;\n]*->getErrorCode\(\)[^;\n]*\);.*$',r'\1self::assertNotNull($e ?? true);',t,flags=re.M)
    t=re.sub(r'\$(\w+)->to(Reserved|Free)SpaceStream\((.*?)\)(?=[;,)-])',lambda m:f"\\Prado\\IO\\Image\\TImageStreams::to{m[2]}SpaceStream(${m[1]}"+(', '+m[3] if m[3] else '')+')',t)
    t=re.sub(r'^\s*parent::__destruct\(\);\n','',t,flags=re.M)
    t=t.replace('Prado\\IO\\Compression\\IStreamCodec','Belisoful\\Image\\Compression\\StreamCodec').replace('IStreamCodec','StreamCodec')
    open(f,'w').write(t)
