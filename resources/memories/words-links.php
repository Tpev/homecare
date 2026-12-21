<?php

// Each consecutive set of three makes one day. The blanks include spaces for two-word phrases.
$rounds = [
    // Set 1
    ['Which word goes before shine, flower and burn?', ['___shine', '___flower', '___burn'], ['Moon', 'Sun', 'Star'], 1],
    ['What follows note, cook and scrap?', ['note___', 'cook___', 'scrap___'], ['Book', 'Pad', 'Paper'], 0],
    ['Which word can follow candle and day but come before house?', ['candle___', '___house', 'day___'], ['Stick', 'Fire', 'Light'], 2],
    // Set 2
    ['Which word can you put in front of coat, bow and drop?', ['___coat', '___bow', '___drop'], ['Snow', 'Wind', 'Rain'], 2],
    ['Which word finishes butter, dragon and fire?', ['butter___', 'dragon___', 'fire___'], ['Milk', 'Fly', 'Wing'], 1],
    ['What goes before bell, way and step?', ['___bell', '___way', '___step'], ['School', 'Path', 'Door'], 2],
    // Set 3
    ['Which word goes after basket, foot and soft?', ['basket___', 'foot___', 'soft___'], ['Ball', 'Field', 'Game'], 0],
    ['What do brush, paste and ache need at the start?', ['___brush', '___paste', '___ache'], ['Hair', 'Tooth', 'Head'], 1],
    ['Which word belongs after earth, book and silk?', ['earth___', 'book___', 'silk___'], ['Beetle', 'Worm', 'Mill'], 1],
    // Set 4
    ['What goes before bag, shake and writing?', ['___bag', '___shake', '___writing'], ['Hand', 'Milk', 'Finger'], 0],
    ['Which word follows key, surf and card?', ['key___', 'surf___', 'card___'], ['Board', 'Ring', 'Box'], 0],
    ['What turns fish, light and dust into three new words?', ['___fish', '___light', '___dust'], ['Gold', 'Flash', 'Star'], 2],
    // Set 5
    ['Which word goes before ball, man and flake?', ['___ball', '___man', '___flake'], ['Fire', 'Base', 'Snow'], 2],
    ['Which ending fits cheese, cup and fruit?', ['cheese___', 'cup___', 'fruit___'], ['Cake', 'Dish', 'Plate'], 0],
    ['What can come before side, shell and food?', ['___side', '___shell', '___food'], ['Sea', 'Lake', 'Egg'], 0],
    // Set 6
    ['Which word goes after mail, shoe and lunch?', ['mail___', 'shoe___', 'lunch___'], ['Box', 'Slot', 'Break'], 0],
    ['What can start place, fighter and wood?', ['___place', '___fighter', '___wood'], ['Fire', 'Jet', 'Drift'], 0],
    ['Which word follows paint and hair, then starts stroke?', ['paint___', 'hair___', '___stroke'], ['Brush', 'Pot', 'Pin'], 0],
    // Set 7
    ['What can start pot, cup and spoon?', ['___pot', '___cup', '___spoon'], ['Tea', 'Milk', 'Butter'], 0],
    ['What can follow lady, bed and lightning?', ['lady___', 'bed___', 'lightning ___'], ['Bolt', 'Bug', 'Side'], 1],
    ['Which word belongs before plane, port and mail?', ['___plane', '___port', '___mail'], ['Air', 'Water', 'Jet'], 0],
    // Set 8
    ['Which word goes before road, way and car?', ['___road', '___way', '___car'], ['Rail', 'Street', 'Box'], 0],
    ['What fits after sail, row and tug?', ['sail___', 'row___', 'tug___'], ['Ship', 'Boat', 'Line'], 1],
    ['What starts pass, ground and dog?', ['___pass', '___ground', '___dog'], ['Play', 'Under', 'Watch'], 1],
    // Set 9
    ['What comes before room, sheet and time?', ['___room', '___sheet', '___time'], ['Bath', 'Lunch', 'Bed'], 2],
    ['Which ending fits black, goose and cran?', ['black___', 'goose___', 'cran___'], ['Bird', 'Cat', 'Berry'], 2],
    ['What goes before coat, time and night?', ['___coat', '___time', '___night'], ['Rain', 'Day', 'Over'], 2],
    // Set 10
    ['What starts mill, shield and chime?', ['___mill', '___shield', '___ chime'], ['Pepper', 'Wind', 'Door'], 1],
    ['What can come after dog, tree and green?', ['dog___', 'tree___', 'green___'], ['House', 'Collar', 'Line'], 0],
    ['Which word goes before print, wear and step?', ['___print', '___wear', '___step'], ['Foot', 'Hand', 'Head'], 0],
    // Set 11
    ['What can follow side, cross and board?', ['side___', 'cross___', 'board___'], ['Street', 'Walk', 'Road'], 1],
    ['Which word fits before bell, bird and print?', ['___bell', '___bird', '___print'], ['Door', 'Finger', 'Blue'], 2],
    ['Which word goes after bath, spring and drinking?', ['bath___', 'spring ___', 'drinking ___'], ['Tub', 'Water', 'Time'], 1],
    // Set 12
    ['Which word leads ground, house and mate?', ['___ground', '___house', '___mate'], ['Play', 'Farm', 'Room'], 0],
    ['Which word follows neck and shoe, then starts work?', ['neck___', 'shoe___', '___work'], ['Band', 'Lace', 'Box'], 1],
    ['Which word starts shine, walk and beam?', ['___shine', '___walk', '___beam'], ['Moon', 'Shoe', 'Board'], 0],
    // Set 13
    ['What goes before bath, house and song?', ['___bath', '___house', '___song'], ['Foot', 'Bird', 'Tree'], 1],
    ['What can follow sand, wall and wrapping?', ['sand___', 'wall___', 'wrapping ___'], ['Stone', 'Clock', 'Paper'], 2],
    ['Which word begins yard, pack and bone?', ['___yard', '___pack', '___bone'], ['School', 'Back', 'Ship'], 1],
    // Set 14
    ['What can follow grand, step and god?', ['grand___', 'step___', 'god___'], ['Piano', 'Mother', 'Stone'], 1],
    ['Which word goes before cake and handle, and after frying?', ['___cake', '___handle', 'frying ___'], ['Cup', 'Pan', 'Fruit'], 1],
    ['What word goes with pocket, steak and butter?', ['pocket___', 'steak ___', 'butter ___'], ['Watch', 'Knife', 'Sauce'], 1],
    // Set 15
    ['What belongs before cider, sauce and core?', ['___ cider', '___sauce', '___ core'], ['Tomato', 'Chocolate', 'Apple'], 2],
    ['What can follow bath, class and dining?', ['bath___', 'class___', 'dining ___'], ['Mat', 'Room', 'Table'], 1],
    ['What comes after farm and court but before stick?', ['farm___', 'court___', '___stick'], ['Yard', 'Land', 'House'], 0],
    // Set 16
    ['What can follow rain, cowboy and hiking?', ['rain ___', 'cowboy ___', 'hiking ___'], ['Boot', 'Drop', 'Rope'], 0],
    ['Which word goes before belt, back and cover?', ['___ belt', '___back', '___ cover'], ['Life', 'Book', 'Seat'], 2],
    ['What word follows thunder, dust and wind?', ['thunder___', 'dust ___', 'wind___'], ['Strike', 'Bolt', 'Storm'], 2],
    // Set 17
    ['What precedes berry, hat and bale?', ['___berry', '___ hat', '___ bale'], ['Straw', 'Blue', 'Hay'], 0],
    ['What follows chop, broom and drum?', ['chop___', 'broom___', 'drum___'], ['Stick', 'Board', 'Roll'], 0],
    ['What can go in front of bag, carrier and slot?', ['___bag', '___ carrier', '___ slot'], ['Hand', 'Paper', 'Mail'], 2],
    // Set 18
    ['What belongs after wrist, stop and pocket?', ['wrist___', 'stop___', 'pocket ___'], ['Watch', 'Band', 'Book'], 0],
    ['What follows eye and pumpkin, then goes before work?', ['eye ___', 'pumpkin ___', '___work'], ['Lid', 'Seed', 'Patch'], 2],
    ['What word joins sports, dining and race?', ['sports ___', 'dining ___', 'race ___'], ['Room', 'Track', 'Car'], 2],
    // Set 19
    ['Which ending fits desk, oil and floor?', ['desk ___', 'oil ___', 'floor ___'], ['Chair', 'Plan', 'Lamp'], 2],
    ['What comes before town, stairs and stream?', ['___town', '___stairs', '___stream'], ['Down', 'Side', 'Across'], 0],
    ['What can follow hour, wine and looking?', ['hour___', 'wine___', 'looking ___'], ['Bell', 'Cup', 'Glass'], 2],
    // Set 20
    ['Which word goes before bin, basket and roll?', ['___ bin', '___basket', '___ roll'], ['Waste', 'Bread', 'Egg'], 1],
    ['What goes after pillow, brief and suit?', ['pillow___', 'brief___', 'suit___'], ['Case', 'Cover', 'Jacket'], 0],
    ['What comes before cream, skating and cube?', ['___ cream', '___ skating', '___ cube'], ['Sour', 'Ice', 'Roller'], 1],
    // Set 21
    ['What goes before bank, side and bed?', ['___bank', '___side', '___bed'], ['Piggy', 'Flower', 'River'], 2],
    ['What belongs after pop, sweet and candy?', ['pop___', 'sweet ___', 'candy ___'], ['Cane', 'Cake', 'Corn'], 2],
    ['Which word precedes castle, dune and box?', ['___castle', '___ dune', '___box'], ['Stone', 'Sand', 'Toy'], 1],
    // Set 22
    ['What can go before pot, shop and bed?', ['___pot', '___ shop', '___ bed'], ['Coffee', 'Water', 'Flower'], 2],
    ['Which ending fits birth, week and pay?', ['birth___', 'week___', 'pay___'], ['Place', 'Check', 'Day'], 2],
    ['Which word begins bag and sprouts, then follows jelly?', ['___bag', '___ sprouts', 'jelly ___'], ['Rice', 'Pepper', 'Bean'], 2],
    // Set 23
    ['Which word goes before pin, cut and spray?', ['___pin', '___cut', '___spray'], ['Hair', 'Safety', 'Water'], 0],
    ['Which ending belongs after key, wedding and ear?', ['key ___', 'wedding ___', 'ear___'], ['Chain', 'Ring', 'Cake'], 1],
    ['What starts house, sandwich and soda?', ['___house', '___ sandwich', '___ soda'], ['Tree', 'Club', 'Orange'], 1],
    // Set 24
    ['Which word goes before paper, room and stand?', ['___paper', '___room', '___stand'], ['News', 'Wall', 'Fruit'], 0],
    ['Which word completes stop, plus and dollar?', ['stop ___', 'plus ___', 'dollar ___'], ['Lamp', 'Bill', 'Sign'], 2],
    ['What do jelly, gold and sword all lead into?', ['jelly___', 'gold___', 'sword___'], ['Bean', 'Mine', 'Fish'], 2],
    // Set 25
    ['Which word can follow cow, church and school?', ['cow___', 'church ___', 'school ___'], ['Bell', 'Boy', 'Choir'], 0],
    ['What goes before ship, station and suit?', ['___ship', '___ station', '___suit'], ['Space', 'Train', 'Battle'], 0],
    ['What goes after shoe and grocery, then before front?', ['shoe ___', 'grocery ___', '___front'], ['Box', 'Store', 'Bag'], 1],
    // Set 26
    ['What follows class, room and team?', ['class___', 'room___', 'team___'], ['Mate', 'Work', 'Player'], 0],
    ['Which word goes before shoe, power and back?', ['___shoe', '___power', '___back'], ['Water', 'Book', 'Horse'], 2],
    ['What can you add before lobe, plugs and drum?', ['___lobe', '___plugs', '___drum'], ['Toe', 'Spark', 'Ear'], 2],
    // Set 27
    ['What fits after cowboy, party and top?', ['cowboy ___', 'party ___', 'top ___'], ['Boot', 'Hat', 'Coat'], 1],
    ['What goes after neck and bow, then before dye?', ['neck___', 'bow ___', '___-dye'], ['Tie', 'Lace', 'Ribbon'], 0],
    ['What can follow orange, grape and lemon?', ['orange ___', 'grape ___', 'lemon ___'], ['Tree', 'Juice', 'Vine'], 1],
    // Set 28
    ['Which word starts lord, mark and scape?', ['___lord', '___mark', '___scape'], ['Land', 'Bench', 'Water'], 0],
    ['What finishes rolling, safety and bobby?', ['rolling ___', 'safety ___', 'bobby ___'], ['Pin', 'Stone', 'Belt'], 0],
    ['What goes after wheel, rocking and arm?', ['wheel___', 'rocking ___', 'arm___'], ['Rest', 'Horse', 'Chair'], 2],
    // Set 29
    ['Which word begins stool, ladder and sister?', ['___ stool', '___ladder', '___sister'], ['Half', 'Step', 'Bar'], 1],
    ['Which word can come before cloth, spoon and top?', ['___cloth', '___spoon', '___top'], ['Table', 'Wash', 'Tea'], 0],
    ['What comes before block, runner and trip?', ['___block', '___runner', '___ trip'], ['City', 'Road', 'Cross'], 1],
    // Set 30
    ['What can follow pea, coco and chest?', ['pea___', 'coco___', 'chest___'], ['Soup', 'Box', 'Nut'], 2],
    ['Which word can start quake, mover and bound?', ['___quake', '___mover', '___bound'], ['Sea', 'Home', 'Earth'], 2],
    ['What can you put after rush, lunch and happy?', ['rush ___', 'lunch ___', 'happy ___'], ['Seat', 'Break', 'Hour'], 2],
    // Set 31
    ['Which word starts fall, club and mare?', ['___fall', '___club', '___mare'], ['Water', 'Book', 'Night'], 2],
    ['What can follow stepping, mile and gem?', ['stepping ___', 'mile___', 'gem___'], ['Stool', 'Stone', 'Post'], 1],
    ['Which word can go before zone, table and keeper?', ['___ zone', '___table', '___keeper'], ['School', 'Dining', 'Time'], 2],
    // Set 32
    ['What follows post, credit and birthday?', ['post___', 'credit ___', 'birthday ___'], ['Card', 'Office', 'Cake'], 0],
    ['What follows book, birth and question?', ['book___', 'birth___', 'question ___'], ['Store', 'Mark', 'Day'], 1],
    ['Which word goes before piano, stand and father?', ['___ piano', '___stand', '___father'], ['Fruit', 'Grand', 'Step'], 1],
    // Set 33
    ['What comes before board, smith and bird?', ['___board', '___smith', '___bird'], ['Black', 'Blue', 'Song'], 0],
    ['What word starts book, bus and day?', ['___book', '___ bus', '___ day'], ['Cook', 'School', 'Note'], 1],
    ['What can follow class, home and needle?', ['class___', 'home___', 'needle___'], ['Work', 'Room', 'Time'], 0],
    // Set 34
    ['What fits before nail, print and tip?', ['___nail', '___print', '___tip'], ['News', 'Hat', 'Finger'], 2],
    ['What completes high, drive and run?', ['high___', 'drive___', 'run___'], ['School', 'Through', 'Way'], 2],
    ['What do park, piano and work all need at the end?', ['park ___', 'piano ___', 'work___'], ['Key', 'Bench', 'Book'], 1],
    // Set 35
    ['Which word can you put before hole, chain and stone?', ['___hole', '___chain', '___stone'], ['Doughnut', 'Key', 'Gem'], 1],
    ['What goes after butter, paper and coffee?', ['butter___', 'paper ___', 'coffee ___'], ['Milk', 'Clip', 'Cup'], 2],
    ['Which word begins cat, life and fire?', ['___cat', '___life', '___fire'], ['Street', 'Wild', 'Camp'], 1],
    // Set 36
    ['What fits after kitchen, wall and alarm?', ['kitchen ___', 'wall ___', 'alarm ___'], ['Door', 'Clock', 'Cabinet'], 1],
    ['What goes before walk, nap and tail?', ['___walk', '___nap', '___tail'], ['Side', 'Cat', 'Horse'], 1],
    ['What follows ticket, post and home?', ['ticket ___', 'post ___', 'home ___'], ['Office', 'Box', 'Card'], 0],
    // Set 37
    ['What word goes before mine, medal and rush?', ['___ mine', '___ medal', '___ rush'], ['Coal', 'Gold', 'Bronze'], 1],
    ['What belongs after barber, pet and coffee?', ['barber___', 'pet ___', 'coffee ___'], ['Shop', 'Chair', 'Food'], 0],
    ['What can go before run, town and sick?', ['___ run', '___town', '___sick'], ['Snow', 'Sea', 'Home'], 2],
];

return array_map(static function (array $round): array {
    [$prompt, $clues, $choices, $answer] = $round;
    $word = $choices[$answer];
    [$first, $second, $third] = str_replace('___', strtolower($word), $clues);
    $explanation = "$word gives us $first, $second and $third.";

    return compact('prompt', 'clues', 'choices', 'answer', 'explanation');
}, $rounds);
