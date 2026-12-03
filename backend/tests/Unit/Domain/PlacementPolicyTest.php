<?php
declare(strict_types=1);

namespace Adashe\Tests\Unit\Domain;

use Adashe\Domain\Board\PlacementPolicy;
use Adashe\Domain\Board\PlacementSlot;
use Adashe\Domain\Board\ReferralCodeGenerator;
use Adashe\Domain\Board\TreeNode;
use Adashe\Domain\Board\TreeReader;
use PHPUnit\Framework\TestCase;

/**
 * REQ-BC-003 (BFS spill under the referrer) and REQ-BC-004 (no successive
 * same-person positions), on in-memory trees.
 */
final class PlacementPolicyTest extends TestCase
{
    /** @var array<int,array{pi:int,l:?int,r:?int}> */
    private array $tree = [];

    private function reader(): TreeReader
    {
        return new class ($this->tree) implements TreeReader {
            public int $queries = 0;
            /** @param array<int,array{pi:int,l:?int,r:?int}> $t */
            public function __construct(private array $t) {}
            public function nodes(array $ids): array
            {
                $this->queries++;
                $out = [];
                foreach ($ids as $id) {
                    if (isset($this->t[$id])) {
                        $out[$id] = new TreeNode($id, $this->t[$id]['pi'], $this->t[$id]['l'], $this->t[$id]['r']);
                    }
                }
                return $out;
            }
        };
    }

    private function node(int $id, int $pi): void
    {
        $this->tree[$id] = ['pi' => $pi, 'l' => null, 'r' => null];
    }

    /** Simulate the placement the service performs. */
    private function place(int $referrer, int $newId, int $pi): ?PlacementSlot
    {
        $slot = (new PlacementPolicy($this->reader()))->findSlot($referrer, $pi);
        if ($slot !== null) {
            $this->node($newId, $pi);
            $this->tree[$slot->parentId][$slot->side === PlacementSlot::LEFT ? 'l' : 'r'] = $newId;
        }
        return $slot;
    }

    private static function slotLabel(?PlacementSlot $s): string
    {
        return $s === null ? 'none' : $s->parentId . ':' . $s->side;
    }

    public function testPlacesUnderReferrerLeftThenRight(): void
    {
        $this->node(1, 100);
        $this->assertSame('1:LEFT', self::slotLabel($this->place(1, 2, 200)));
        $this->assertSame('1:RIGHT', self::slotLabel($this->place(1, 3, 300)));
    }

    public function testSpillsBreadthFirstLeftmostOnceReferrerIsFull(): void
    {
        $this->node(1, 100);
        $order = [];
        foreach (range(2, 15) as $id) {   // 14 different people
            $order[] = self::slotLabel($this->place(1, $id, $id * 10));
        }
        $this->assertSame([
            '1:LEFT', '1:RIGHT',                                 // referrer's own slots
            '2:LEFT', '2:RIGHT', '3:LEFT', '3:RIGHT',            // level 2, left to right
            '4:LEFT', '4:RIGHT', '5:LEFT', '5:RIGHT', '6:LEFT', '6:RIGHT', '7:LEFT', '7:RIGHT',
        ], $order);
    }

    public function testSpillStaysInsideTheReferrersSubtree(): void
    {
        // 1 -> (2, 3); referrer is 3: spill must never go under 2.
        $this->node(1, 100);
        $this->place(1, 2, 200);
        $this->place(1, 3, 300);
        $this->assertSame('3:LEFT', self::slotLabel($this->place(3, 4, 400)));
        $this->assertSame('3:RIGHT', self::slotLabel($this->place(3, 5, 500)));
        $this->assertSame('4:LEFT', self::slotLabel($this->place(3, 6, 600)));
    }

    public function testDepthBelowReferrerIsReported(): void
    {
        $this->node(1, 100);
        $this->assertSame(1, $this->place(1, 2, 200)->depthBelowReferrer);
        $this->place(1, 3, 300);
        $this->assertSame(2, $this->place(1, 4, 400)->depthBelowReferrer);
    }

    public function testNeverDirectlyUnderTheSamePerson(): void
    {
        // Referrer 1 (person 100) is full: 2 (person 500), 3 (person 300). Person 500 joins again.
        $this->node(1, 100);
        $this->place(1, 2, 500);
        $this->place(1, 3, 300);
        // BFS would pick 2:LEFT, but 2 belongs to person 500 -> skip to 3:LEFT.
        $this->assertSame('3:LEFT', self::slotLabel($this->place(1, 4, 500)));
    }

    public function testNeverBesideTheSamePerson(): void
    {
        // Referrer 1 has LEFT = person 500. Person 500 joins again: RIGHT of 1 would be beside it.
        $this->node(1, 100);
        $this->place(1, 2, 500);
        $this->place(1, 3, 300);   // fill RIGHT with someone else first, then check the next level
        $this->place(1, 4, 400);   // -> 2:LEFT (under person 500, fine for person 400)
        // Person 400 again: 2:RIGHT would be beside its own BC at 2:LEFT -> skip to 3:LEFT.
        $this->assertSame('3:LEFT', self::slotLabel($this->place(1, 5, 400)));
    }

    public function testDifferentPersonMustInterveneOtherwiseNoSlot(): void
    {
        // Referrer 1 has only one child, person 500. Person 500 again: RIGHT is beside, LEFT-child is own -> none.
        $this->node(1, 100);
        $this->place(1, 2, 500);
        $this->assertNull($this->place(1, 3, 500));
        // Once a different person takes RIGHT, person 500 fits under them.
        $this->place(1, 3, 300);
        $this->assertSame('3:LEFT', self::slotLabel($this->place(1, 4, 500)));
    }

    public function testReferrerOwnedBySamePersonIsSkippedButSubtreeSearched(): void
    {
        // (Self-referral is rejected by the service; the policy itself stays safe.)
        $this->node(1, 100);
        $this->assertNull($this->place(1, 2, 100));
    }

    public function testLoadsOneQueryPerLevel(): void
    {
        $this->node(1, 1);
        for ($id = 2; $id <= 1023; $id++) {                 // complete tree of depth 9
            $this->place(1, $id, $id);
        }
        $reader = $this->reader();
        $slot = (new PlacementPolicy($reader))->findSlot(1, 99999);
        $this->assertSame(PlacementSlot::LEFT, $slot->side);
        $this->assertSame(10, $slot->depthBelowReferrer);
        $this->assertLessThanOrEqual(11, $reader->queries);
    }

    public function testReferralCodesAreTenUnambiguousCharacters(): void
    {
        $g = new ReferralCodeGenerator();
        $seen = [];
        for ($i = 0; $i < 2000; $i++) {
            $c = $g->generate();
            $this->assertMatchesRegularExpression('/^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{10}$/', $c);
            $seen[$c] = true;
        }
        $this->assertCount(2000, $seen);
        $this->assertSame('A1B2C3D4E5', ReferralCodeGenerator::normalise(' a1b2c3d4e5 '));
    }
}
